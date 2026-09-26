<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Pages;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\NotionSync\NotionClient;
use GatherGrove\NotionSync\Repository\Pages;

/**
 * Fetches a registered Notion page and stores its rendered content.
 *
 * The read counterpart to `SubmissionSyncer`, and deliberately a separate class:
 * they share nothing but the HTTP client, and the failure vocabulary is
 * different. A submission that fails is retried and eventually dead-lettered; a
 * wiki page that fails keeps serving the content it already has, because a
 * slightly stale class schedule is worth far more to a member than an empty tab.
 *
 * @since 0.49.0
 */
final class PageSyncer
{
    /** How deep nested blocks are followed. One level covers real wiki pages. */
    private const CHILD_DEPTH = 1;

    public function __construct(private readonly NotionClient $client)
    {
    }

    /**
     * Refresh one page.
     *
     * @return string The resulting status — see the Pages::STATUS_* constants.
     */
    public function sync(string $pageId): string
    {
        $page = $this->client->getPage($pageId);

        if ($page === null) {
            // 🚨 404 and 403 are the page being gone or unshared — a state that
            // will not resolve on a retry, so it is recorded as orphaned and
            // stops consuming refresh passes. Anything else is transient and
            // stays in rotation.
            $status = in_array($this->client->lastStatus(), [403, 404], true)
                ? Pages::STATUS_ORPHANED
                : Pages::STATUS_FAILED;

            Pages::markFailed($pageId, $status, (string) ($this->client->getLastError() ?? 'unknown error'));

            return $status;
        }

        // Notion returns `archived`/`in_trash` for a page moved to the bin. It
        // still fetches, so without this the tab would keep showing content the
        // studio thinks they deleted.
        if (($page['archived'] ?? false) === true || ($page['in_trash'] ?? false) === true) {
            Pages::markFailed($pageId, Pages::STATUS_ORPHANED, 'The page is in Notion\'s trash.');

            return Pages::STATUS_ORPHANED;
        }

        $blocks = $this->client->getBlockChildren($pageId);

        if ($blocks === null) {
            Pages::markFailed($pageId, Pages::STATUS_FAILED, (string) ($this->client->getLastError() ?? 'unknown error'));

            return Pages::STATUS_FAILED;
        }

        $blocks = $this->attachChildren($blocks, self::CHILD_DEPTH);

        Pages::store($pageId, [
            'title'            => self::titleOf($page),
            'html'             => BlockRenderer::toHtml($blocks),
            'url'              => (string) ($page['url'] ?? ''),
            'status'           => Pages::STATUS_SYNCED,
            'notion_edited_at' => self::editedAt($page),
            'last_error'       => null,
        ]);

        return Pages::STATUS_SYNCED;
    }

    /**
     * Fetch one level of children for the blocks that have them.
     *
     * ⚠ Only for blocks Notion flags `has_children`, and only to the given
     * depth. A wiki page is a document, not a tree to walk exhaustively, and
     * this runs on a cron pass shared with everything else.
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>
     */
    private function attachChildren(array $blocks, int $depth): array
    {
        if ($depth < 1) {
            return $blocks;
        }

        foreach ($blocks as $i => $block) {
            if (($block['has_children'] ?? false) !== true) {
                continue;
            }

            $id = (string) ($block['id'] ?? '');

            if ($id === '') {
                continue;
            }

            $children = $this->client->getBlockChildren($id);

            if ($children !== null && $children !== []) {
                $blocks[$i]['__children'] = $this->attachChildren($children, $depth - 1);
            }
        }

        return $blocks;
    }

    /**
     * A page's title, from whichever property holds it.
     *
     * A page in a database has its title on a `title`-typed PROPERTY whose name
     * the studio chose; a standalone page has it under the literal key `title`.
     * Both are wiki-tab candidates.
     *
     * @param array<string,mixed> $page
     */
    public static function titleOf(array $page): string
    {
        foreach ((array) ($page['properties'] ?? []) as $property) {
            if (is_array($property) && ($property['type'] ?? '') === 'title') {
                $text = BlockRenderer::plainText($property['title'] ?? []);

                if ($text !== '') {
                    return $text;
                }
            }
        }

        return '';
    }

    /** @param array<string,mixed> $page */
    private static function editedAt(array $page): ?string
    {
        $raw = (string) ($page['last_edited_time'] ?? '');

        if ($raw === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($raw))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Exception) {
            return null;
        }
    }
}
