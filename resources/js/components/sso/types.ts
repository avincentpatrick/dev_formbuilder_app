/**
 * The wire contract for the SSO settings surface (P1a — ADR-0016).
 *
 * Mirrors `App\Services\Sso\SsoConnectionPresenter` field for field, so a fixture that type-checks here is
 * a fixture the server could actually have sent — the `components/domains/types.ts` posture.
 *
 * ⚠️ THERE IS DELIBERATELY NO FIELD THAT COULD CARRY A CERTIFICATE BODY. The presenter never emits
 * `idp_certificates`, and the absence of a place to put it is what makes vue-tsc a second guard on that:
 * a future prop spread that leaked the column would not type-check against this file.
 */

/** How a single signing certificate stands right now. Derived server-side so a skewed browser clock cannot disagree. */
export type CertificateState = 'valid' | 'expiring_soon' | 'expired' | 'not_yet_valid' | 'unreadable';

/** The one word the page leads with, across the whole certificate set. */
export type CertificateRollupState = 'ok' | 'expiring_soon' | 'expired' | 'not_yet_valid' | 'unreadable';

export type SsoStatus = 'draft' | 'active' | 'disabled';

export interface SsoCertificateRow {
    /** Subject CN. Null when the certificate is unreadable, or when a multi-valued RDN makes it ambiguous. */
    subject: string | null;
    issuer: string | null;
    serial: string | null;
    /** First 12 hex of this certificate's own SHA-256 — the value an IdP console labels "Thumbprint". */
    thumbprint_short: string | null;
    not_before: string | null;
    not_after: string | null;
    /** Signed: negative means it expired that many days ago. Server-computed. */
    expires_in_days: number | null;
    state: CertificateState;
}

export interface SsoConnectionRow {
    status: SsoStatus;
    status_label: string;
    protocol_label: string;
    /** Whether the protocol endpoints may serve — `status` AND a non-empty key set. */
    serves_protocol: boolean;
    idp_entity_id: string;
    idp_sso_url: string;
    name_id_format: string;
    /** False when an import stored a urn the four-option picker cannot represent; the control renders read-only. */
    name_id_format_known: boolean;
    /** This application resolves identities by email, so anything else will not match a user. */
    name_id_format_is_email: boolean;
    jit_provisioning_enabled: boolean;
    default_role_name: string;
    default_role_label: string;
    attribute_map: Record<string, string>;
    /** First 12 hex of the SHA-256 over the whole certificate SET. Not the same thing as a thumbprint. */
    fingerprint_short: string;
    certificate_count: number;
    certificates: SsoCertificateRow[];
    certificates_state: CertificateRollupState;
    /** Prose instruction, not a status. Null when there is nothing to do. */
    certificate_warning: string | null;
    metadata_imported_at: string | null;
    /** Null until P1b lands the login round trip. */
    last_login_at: string | null;
}

/** The values an admin pastes into their identity provider's console. */
export interface SsoServiceProvider {
    entity_id: string;
    acs_url: string;
    metadata_url: string;
    /**
     * Where a member starts a sign-in (P1b). The odd one out: the three above are for the IdP, this one is
     * for the workspace's own people — a bookmark, an intranet tile, or the IdP's "sign-in page URL" field.
     */
    login_url: string;
}

export interface SsoOption {
    value: string;
    label: string;
}

/**
 * One refused sign-in, as the workspace's own admin sees it (P1c — ADR-0016 §D26).
 *
 * ⚠️ `reason_label` AND `hint` ARE COMPOSED SERVER-SIDE, from `App\Enums\SsoFailureReason`. There is
 * deliberately no map from `reason` to prose in this package: the database CHECK, the log token and the
 * sentence an admin reads all come from one enum, and a second copy here is how the two come to disagree
 * about a case somebody added to only one of them.
 */
export interface SsoFailureRow {
    id: string;
    /** The stable machine token — for grouping and for correlating with a log line, never for display. */
    reason: string;
    reason_label: string;
    /** An instruction, not a restatement: what the admin should go and do about it. */
    hint: string;
    /** Null unless a verified signature vouched for the address. Never taken from an unvalidated document. */
    subject_email: string | null;
    /** The `InResponseTo` the response claimed, when it was shaped like an id this service provider mints. */
    request_id: string | null;
    ip_address: string | null;
    occurred_at: string;
}

/**
 * One email domain this workspace has claimed for single sign-on (M293, `R-387dd26e` — ADR-0016 §D34). A verified
 * domain is what lets a NEW person with an address in it join through the identity provider.
 */
export interface SsoDomainRow {
    domain: string;
    status: 'pending' | 'verified';
    /** The TXT record to publish — only while pending: nothing checks a verified email domain again. */
    verification: { type: 'TXT'; name: string; value: string } | null;
    verified_at: string | null;
    last_checked_at: string | null;
    failure_reason: 'not_found' | 'mismatch' | 'lookup_failed' | null;
    /** What to do about the last check, composed server-side. Null when it found nothing wrong, or none ran. */
    failure_hint: string | null;
}

export interface SsoPageProps {
    data: SsoConnectionRow | null;
    sp: SsoServiceProvider;
    /**
     * The twenty most recent refusals. Empty when nothing is configured, and empty is the ordinary state —
     * the panel is a diagnostic, not a feed. The store behind it is trimmed on every write, so this is a
     * page rather than an archive.
     */
    failures: SsoFailureRow[];
    /** The workspace's email domains, newest first — present with or without a connection. */
    domains: SsoDomainRow[];
    roles: SsoOption[];
    nameIdFormats: SsoOption[];
    attributeKeys: string[];
    can: {
        /** Owner/Admin AND the plan — gates import and the policy controls. */
        configure: boolean;
        /** Owner/Admin alone. Disable and Remove stay available after a downgrade (ADR-0016 §D5). */
        manage: boolean;
    };
    entitled: boolean;
}

/**
 * The `/settings` signpost prop. `visible` is `entitled OR configured OR holding an email domain` — wider than the
 * custom-domains card, on purpose.
 */
export interface SsoSettingsCard {
    visible: boolean;
    configured: boolean;
    entitled: boolean;
    status: SsoStatus | null;
    status_label: string | null;
}
