<?php
/**
 * LicenseProvider — canonical license-provider contract for the Gather Grove ecosystem.
 *
 * The abstraction every Gather Grove plugin uses to read its license state.
 * Booking's Freemius integration (`GatherGrove\Booking\Licensing\FreemiusProvider`)
 * is the first implementation; Forms, Companion, and any future paid plugin
 * consume this interface unchanged. Extracted from Booking into
 * gather-grove-core per ecosystem-conventions.md §10/§10.1 (the contract +
 * plan vocabulary live here; each plugin keeps its own SDK adapter, its
 * feature-key → plan map, and its FeatureGate consumer wrapper). Booking keeps
 * a `class_alias()` shim from the old `GatherGrove\Booking\Licensing\LicenseProvider`
 * name for one major release.
 *
 * No SDK-specific types appear in any signature. Returns are scalars
 * (bool, int, ?string, string) so an alternate implementation (Kill Bill,
 * ARI, a hypothetical self-hosted gateway) can drop in without a contract
 * change. The interface is the contract; implementations supply the
 * upstream behavior.
 *
 * ============================================================
 * # Five-state behavior contract
 * ============================================================
 *
 * Every method MUST behave consistently across these five states. The
 * matrix per method below is the canonical contract; implementations
 * diverging from it are non-conforming.
 *
 *   State A — anonymous:
 *       WP.org install, no opt-in. The user has never engaged the
 *       license layer; the integration is dormant.
 *   State B — free connected:
 *       WP.org install, opted in to free plan via the SDK's opt-in
 *       dialog. License layer is active but no paid features unlocked.
 *   State C — paid active:
 *       A paid license is on file and currently in good standing.
 *   State D — paid expired:
 *       A paid license existed but its term has lapsed without renewal.
 *   State E — upstream unreachable:
 *       The license server is down, the network is partitioned, or the
 *       auth handshake timed out. State E overlays A–D and splits into
 *       two sub-states by cache TTL:
 *         E1 — within 24h of last successful upstream read. Return
 *              cached last-known-good values.
 *         E2 — cache stale (> 24h). Fail closed: return the free-tier
 *              defaults documented per-method below.
 *
 * ============================================================
 * # Cache TTL contract
 * ============================================================
 *
 * Implementations MUST cache the last-known-good state on every
 * successful upstream call. Cache shape (suggested wp_options row,
 * keyed `gg_license_cache`):
 *
 *   {
 *     "plan": "professional",
 *     "is_pro": true,
 *     "is_trial": false,
 *     "is_active": true,
 *     "features": ["waitlist", "recurring-bookings", ...],
 *     "site_count_limit": 3,
 *     "license_key": "...",   // optional; treat as secret
 *     "last_check_at": 1716240000
 *   }
 *
 * On upstream failure, read the cache. If `last_check_at + CACHE_TTL_SECONDS
 * > time()`, return cached values (state E1). Otherwise fail closed to the
 * per-method state E2 defaults (state E2).
 *
 * CACHE_TTL_SECONDS = 86400 (24h) is locked at the interface level: long
 * enough to ride out transient outages (most resolve within the hour),
 * short enough that a deliberate license deactivation propagates within a
 * day. Implementations MAY NOT shorten or extend it.
 *
 * ============================================================
 * # Plan slug vocabulary
 * ============================================================
 *
 * `get_plan()` returns one of the `PLAN_*` constants:
 *   - `PLAN_FREE`                  — states A, B, E2-fallback
 *   - `PLAN_STARTER`               — paid: 1 site, limited Pro features
 *   - `PLAN_PROFESSIONAL`          — paid: up to 3 sites, full Pro features
 *   - `PLAN_AGENCY`                — paid: unlimited sites, full Pro + payouts
 *   - `PLAN_LIFETIME_PROFESSIONAL` — paid: one-time $499, 3 sites, capped 50
 *   - `PLAN_EXPIRED`               — state D — a license existed but lapsed
 *
 * The slug always reflects the **feature-tier**, not the payment-state.
 * Trial state is exposed separately via `is_trial()`. During a 14-day
 * trial of Professional, `get_plan()` returns `PLAN_PROFESSIONAL` and
 * `is_trial()` returns true (these are independent signals). `is_pro()`
 * reads "have they paid?" — false during a trial, true once converted.
 *
 * ============================================================
 * # Free-tier baseline (NEVER gateable)
 * ============================================================
 *
 * Per bundle-handshakes.md §2, the following capabilities are free-tier
 * baseline across the entire Gather Grove ecosystem and MUST remain
 * available regardless of plan:
 *
 *   - `gather_grove/activity` event emission
 *   - `gather_grove/booking/attendance_recorded` hook (the moat)
 *   - `gather_grove/cohort_created` listener
 *   - `gather_grove/register_module` Admin Shell registration
 *   - Ecosystem schema columns on wp_gg_sessions: course_lesson_id,
 *     cohort_id, cohort_position, recording_url, pre_class_space_id
 *   - access_matrix on wp_gg_products and gather_grove/product_purchased
 *
 * Implementations MUST treat the feature keys for these baseline items
 * as always-true in `has_feature()`. The FeatureGate consumer enforces
 * this at the next layer; the provider is the authoritative source.
 *
 * @see docs/ecosystem-conventions.md §10 / §10.1
 * @see docs/bundle-handshakes.md §2
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Licensing;

defined( 'ABSPATH' ) || exit;

interface LicenseProvider {

	/* ------------------------------------------------------------------
	 * Plan slug vocabulary — see interface PHPDoc.
	 * ------------------------------------------------------------------ */

	public const PLAN_FREE                  = 'free';
	public const PLAN_STARTER               = 'starter';
	public const PLAN_PROFESSIONAL          = 'professional';
	public const PLAN_AGENCY                = 'agency';
	public const PLAN_LIFETIME_PROFESSIONAL = 'lifetime_professional';
	public const PLAN_EXPIRED               = 'expired';

	/* ------------------------------------------------------------------
	 * Sentinel values.
	 * ------------------------------------------------------------------ */

	/** Returned by get_site_count_limit() for unlimited-site plans (Agency). */
	public const SITE_COUNT_UNLIMITED = -1;

	/** Cache TTL — see "Cache TTL contract" in interface PHPDoc. Locked. */
	public const CACHE_TTL_SECONDS = 86400;

	/* ------------------------------------------------------------------
	 * Contract methods.
	 * ------------------------------------------------------------------ */

	/**
	 * True if the install has been connected to the license provider.
	 *
	 * "Connected" means the user has either opted in to the free plan
	 * via the SDK's opt-in dialog, or activated a paid (or now-expired)
	 * license. Anonymous WP.org installs that have not seen the opt-in
	 * dialog return false.
	 *
	 * State A:  false
	 * State B:  true
	 * State C:  true
	 * State D:  true (the license existed; expiry doesn't undo activation)
	 * State E1: last-known
	 * State E2: false (fail-closed)
	 *
	 * @return bool
	 */
	public function is_active(): bool;

	/**
	 * True if a paid license is currently in good standing.
	 *
	 * False during trial (use `is_trial()` for that signal), false on the
	 * free plan, false after expiry. The canonical "do they pay us money?"
	 * check.
	 *
	 * Product code MUST NOT branch on `is_pro()` directly — go through
	 * `has_feature()` via `FeatureGate` so feature-to-plan mapping stays
	 * in one place.
	 *
	 * State A:  false
	 * State B:  false
	 * State C:  true
	 * State D:  false
	 * State E1: last-known
	 * State E2: false (fail-closed)
	 *
	 * @return bool
	 */
	public function is_pro(): bool;

	/**
	 * True during an active trial of a paid plan.
	 *
	 * Independent of `is_pro()`. During a trial: `is_pro()` is false,
	 * `is_trial()` is true, `get_plan()` returns the slug of the tier
	 * being trialed. After conversion to paid: `is_trial()` flips false,
	 * `is_pro()` flips true. After trial expiry without conversion:
	 * both return false and `get_plan()` returns `PLAN_FREE`.
	 *
	 * State A:  false
	 * State B:  false
	 * State C:  typically false (paid is post-trial)
	 * State D:  false
	 * State E1: last-known
	 * State E2: false (fail-closed)
	 *
	 * @return bool
	 */
	public function is_trial(): bool;

	/**
	 * True if the install's current plan grants the named feature.
	 *
	 * Feature keys are short, lowercase, hyphen-separated identifiers
	 * (e.g. `waitlist`, `recurring-bookings`, `instructor-payouts-stripe-connect`).
	 * The mapping from keys to plan-eligibility is implementation-specific;
	 * each plugin's provider stores its own canonical map in a private
	 * constant.
	 *
	 * **Free-tier baseline features (see interface PHPDoc) MUST return true
	 * regardless of plan.** This is the single most important conformance
	 * rule on this interface.
	 *
	 * State A:  false (unless baseline feature)
	 * State B:  false (unless baseline feature)
	 * State C:  per implementation map
	 * State D:  false (unless baseline feature)
	 * State E1: last-known
	 * State E2: false (fail-closed; baseline features still true)
	 *
	 * @param string $feature_key
	 * @return bool
	 */
	public function has_feature( string $feature_key ): bool;

	/**
	 * Slug of the active plan.
	 *
	 * One of the `PLAN_*` constants on this interface. Reflects the
	 * **feature-tier**, not the payment-state. During a trial of
	 * Professional, returns `PLAN_PROFESSIONAL` (use `is_trial()` to
	 * detect the trial signal).
	 *
	 * State A:  PLAN_FREE
	 * State B:  PLAN_FREE
	 * State C:  paid plan slug (PLAN_STARTER, _PROFESSIONAL, _AGENCY, _LIFETIME_PROFESSIONAL)
	 * State D:  PLAN_EXPIRED
	 * State E1: last-known
	 * State E2: PLAN_FREE (fail-closed)
	 *
	 * @return string
	 */
	public function get_plan(): string;

	/**
	 * Site-count limit for plans bundling multiple activations.
	 *
	 * `SITE_COUNT_UNLIMITED` (-1) for Agency.
	 * 1 for free / Starter / single-site lifetime.
	 * Higher integers for Professional (3) and Lifetime Professional (3).
	 *
	 * State A:  1
	 * State B:  1
	 * State C:  per plan
	 * State D:  1
	 * State E1: last-known
	 * State E2: 1 (fail-closed)
	 *
	 * @return int
	 */
	public function get_site_count_limit(): int;

	/**
	 * The activated license key, if any.
	 *
	 * Null when no license is active. Implementations MUST NOT log this
	 * value via `Logger` or any audit pipeline; treat as a secret
	 * comparable to a password.
	 *
	 * State A:  null
	 * State B:  null
	 * State C:  key string
	 * State D:  key string (the key still exists; only its term lapsed)
	 * State E1: last-known
	 * State E2: null (fail-closed)
	 *
	 * @return string|null
	 */
	public function get_license_key(): ?string;

	/**
	 * URL of the in-admin license / account management page.
	 *
	 * Always returns a valid admin URL across all five states so upgrade
	 * prompts and "view license" buttons can link unconditionally without
	 * null-checking.
	 *
	 * @return string
	 */
	public function get_admin_url(): string;

	/**
	 * True if the most recent upstream call succeeded within the cache TTL.
	 *
	 * Provided so admin notices and `FeatureGate` diagnostics can surface
	 * "License server unreachable — using cached state" without coupling
	 * to the underlying SDK. Returns true unconditionally for state A
	 * (anonymous installs have no upstream to be unhealthy with).
	 *
	 * State A:  true
	 * State B:  last query result (typically true)
	 * State C:  last query result (typically true)
	 * State D:  last query result (typically true)
	 * State E1: true  (within TTL — cached state is still authoritative)
	 * State E2: false (cache stale; fail-closed mode active)
	 *
	 * @return bool
	 */
	public function is_upstream_healthy(): bool;
}
