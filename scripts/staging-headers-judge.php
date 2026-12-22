<?php

declare(strict_types=1);

/*
 * Staging response-header judge (M101) — separates FETCHING the testing site from JUDGING it.
 *
 * WHY THIS EXISTS.
 *
 * The only thing keeping `iconnect.com.de` out of search results is ONE line of Apache
 * configuration on ONE box: `Header always set X-Robots-Tag "noindex, nofollow, noarchive"`. It is in
 * no tracked file — `git grep` finds no `VirtualHost` anywhere in this repository, and the two
 * web-server files that ARE tracked (`docker/nginx/default.conf`, `public/.htaccess`) do not set this
 * one. No test and no lint read it. So any future vhost edit or Apache reinstall removes it silently,
 * and the first symptom is tester data in a public index. Googlebot is already fetching `/robots.txt`.
 *
 * ⛔ AND THE OBVIOUS FIX — "move it into the application's security-header middleware" — IS REFUTED BY
 * MEASUREMENT, WHICH IS WHY THIS FILE EXISTS INSTEAD. Measured from outside on 2026-09-19:
 * `/robots.txt` and `/favicon.ico` are STATIC FILES Apache serves without invoking PHP at all, and they
 * carry `X-Robots-Tag` while carrying none of the four headers `AppSecurityHeaders` sets. `/up` is the
 * same story one layer up: a PHP route outside every group that middleware is mounted on. No Laravel
 * middleware can put a header on a file PHP never sees, and `/robots.txt` is the one URL crawlers
 * actually fetch. Moving the header would LOSE it on five of the six paths below.
 *
 * ⚠️ THE HEADER IS RESPONSE-SCOPED, WHICH IS THE WHOLE REASON COVERAGE IS PROBED PER-PATH RATHER THAN
 * ONCE. An `X-Robots-Tag` on `/login` says nothing about `/robots.txt`. (HSTS, by contrast, is
 * HOST-scoped — one response carrying it covers the origin — which is why that question was `D54`.)
 *
 * ⛔ AND THIS FILE'S OWN ESTIMATE OF WHAT ARMING HSTS WOULD COST WAS WRONG, CORRECTED HERE BY `M106`.
 * The sentence deleted from the paragraph above said arming it *"is one entry in
 * STAGING_REQUIRED_HEADERS rather than a second gate"*, and `D54` option A repeats that pricing. Both
 * are refuted by this file's own code as it stood:
 *
 *   1. The map modelled REQUIRED TOKENS ONLY — the judging loop computed `array_diff($directives,
 *      $present)` and reported only what was MISSING. `D54` also forbids `includeSubDomains` and
 *      `preload`, and HALF OF WHAT WAS DECIDED COULD NOT BE WRITTEN HERE AT ALL.
 *   2. The tokeniser was `explode(',', $value)`. `X-Robots-Tag` is comma-delimited; **HSTS is
 *      SEMICOLON-delimited** (RFC 6797). Measured before it was changed: `max-age=300;
 *      includeSubDomains` split to the single token `max-age=300; includesubdomains`, so the judge
 *      reported `missing max-age=300` WHILE `max-age=300` WAS PRESENT — a true red for a false reason,
 *      which is worse than a miss because it sends the reader to the wrong line.
 *
 * So the policy below carries a SEPARATOR, a REQUIRE list and a FORBID list per header. A one-token
 * mutation still moves exactly one directive, which is what kept the old shape honest and is preserved.
 *
 * THE THREE-WAY EXIT CONTRACT, reused rather than invented — `scripts/npm-audit-judge.php`,
 * `scripts/tracker-surgery.php` and `scripts/pre-push-guard.php` already publish it:
 *
 *   0  judged, and every required header is present on every probe
 *   1  a required header is missing or weakened — the merge is blocked
 *   2  the responses were never obtained, so NOTHING was judged
 *
 * ⛔ THE DISCRIMINATOR IS THE PAYLOAD, NEVER THE EXIT CODE OF `curl`, AND IT KEYS POSITIVELY. This file
 * asks "did we reach OUR site?" and never "is there no error?" — because the negative form puts every
 * UNRECOGNISED shape (a captive portal, a proxy error page, a truncated capture, a DNS hijack) silently
 * into CLEAN. The positive test is that the `/robots.txt` capture's body is BYTE-IDENTICAL to the
 * tracked `public/robots.txt`. Nothing else in a response is both stable and ours; a status line is
 * not, a `Server:` banner moves with an Apache upgrade, and an HTML body changes every deploy. As a
 * free side effect it also asserts the deployed tree still matches the repository for that file.
 *
 * ⛔ A 5xx IS CANNOT MEASURE, NOT A FAILURE. A 502 from something in front of the site tells us nothing
 * about the site's own header policy. 2xx, 3xx and 4xx are all genuine measurements — the 404 probe is
 * deliberate, because an error path is exactly where a header rule is most often forgotten.
 *
 * ⛔ AND IT REPORTS A FLOOR. `controller-gate` reported "passed" while seeing 49 of 97 files, because a
 * gate with no floor is green when it is blind. STAGING_MIN_PROBES and STAGING_IDENTITY_PROBE are that
 * floor: trimming the probe list down to the one path that is easiest to keep passing is refused here
 * rather than discovered later.
 *
 * ⚠️ NO CONTENT-HASHED PATH MAY EVER BE A PROBE. `/build/assets/app-<hash>.css` was in the first draft
 * of this list and would have gone red on the next deploy, because Vite renames it on every build. A
 * probe must be a path whose name is stable across deploys.
 *
 * ⚠️ THIS FILE MAKES NO NETWORK CALL. Fetching is a separate CI step that is allowed to fail, exactly
 * as `npm audit --json` is, because "the box is unreachable" and "the protection is gone" must not be
 * the same red. See `.github/workflows/ci.yml`.
 *
 * Usage:
 *   php scripts/staging-headers-judge.php --probes
 *   php scripts/staging-headers-judge.php --captures=<dir>
 */

const STAGING_EXIT_OK = 0;
const STAGING_EXIT_BLOCKED = 1;
const STAGING_EXIT_CANNOT_MEASURE = 2;

/**
 * The host the probes are fetched from. Here rather than in `ci.yml` so there is one authority.
 *
 * M253 (`D236`): iConnect Collection's host since the switch to three addresses. The probes are this app's own paths
 * (its `/robots.txt` is the identity anchor below), and they mean the same on `collection.` as they did on the bare
 * name. The portal and iConnect Analytics are judged too since `M283`: see STAGING_OTHER_HOSTS.
 */
const STAGING_HOST = 'collection.iconnect.com.de';

/**
 * The two other names the box answers (M283, `R-93e358f2`): the portal and iConnect Analytics, both BHW Connect
 * through this box's Apache, each carrying `X-Robots-Tag` and HSTS only from its own vhost (runbook §8.5). A lost
 * line there was invisible to every nightly run until this list existed.
 *
 * ⛔ EACH HOST PROVES ITS OWN IDENTITY, AND NEVER BY READING `apps/`. BHW Connect's files are another application's
 *    tree, which no Meridian gate may read, so its `/robots.txt` cannot be the anchor. The anchors are what OUR
 *    configuration puts on those names, measured 2026-12-15:
 *      - the portal serves `/sw.js` from this repository's `public/sw-retire.js`, byte for byte (`M253`);
 *      - iConnect Analytics answers `/` with the vhost's own `RewriteRule "^/$" "https://iconnect.com.de/" [R=302,L]`,
 *        so a 302 to exactly that address is this box's configuration and nothing else's.
 *
 * ⛔ A HOST THAT CANNOT BE MEASURED IS REPORTED ON ITS OWN. When BHW Connect is down its paths answer 5xx through the
 *    proxy, and that must not hide Collection's own judgement. So a host whose identity or capture fails is named as
 *    not measured, the others are still judged, and the exit is 2 only when nothing else is BLOCKED.
 *
 * ⚠️ `X-Content-Type-Options` IS NOT JUDGED HERE. `public/.htaccess` sets it on Collection's static files; these
 *    vhosts do not, and BHW Connect's responses name their own types.
 */
const STAGING_OTHER_HOSTS = [
    'iconnect.com.de' => [
        'probes' => [
            '/',                       // the portal page, BHW Connect through the proxy
            '/robots.txt',             // BHW Connect's, and the one URL crawlers fetch
            '/sw.js',                  // static, from OUR tree, and the identity anchor
            '/nonexistent-static.txt', // 404 — an error path is where a header rule is forgotten
        ],
        'identity' => ['probe' => '/sw.js', 'file' => 'public/sw-retire.js'],
    ],
    'analytics.iconnect.com.de' => [
        'probes' => [
            '/',                       // 302 to the portal, from the vhost's own rule, and the identity anchor
            '/login',                  // 302 to Collection's sign-in, the vhost's other rule
            '/robots.txt',             // BHW Connect's, through the proxy
            '/nonexistent-static.txt', // 404 through the proxy
        ],
        'identity' => ['probe' => '/', 'status' => 302, 'location' => 'https://iconnect.com.de/'],
    ],
];

/** The policies judged on STAGING_OTHER_HOSTS: the two their vhosts set. Each must be a STAGING_REQUIRED_HEADERS key. */
const STAGING_OTHER_HEADERS = ['X-Robots-Tag', 'Strict-Transport-Security'];

/** Refuse another host's probe list trimmed below this. */
const STAGING_OTHER_MIN_PROBES = 3;

/**
 * Header => the policy every probe's response must satisfy. All tokens lower-cased.
 *
 *   separator  the character the header's own grammar delimits directives with. `X-Robots-Tag` is
 *              comma-delimited; `Strict-Transport-Security` is semicolon-delimited (RFC 6797). ⛔ ONE
 *              SEPARATOR FOR BOTH IS WHAT MADE THE OLD SHAPE MIS-REPORT — see the header docblock.
 *   require    directives that must be present. Never empty: a header whose presence alone passes is a
 *              header nobody is judging.
 *   forbid     directives that must be ABSENT. `D54` decided `max-age=300` with no `includeSubDomains`
 *              and no `preload`, and a required-only model cannot express the second half of that.
 *   only       optional: the probes this header is judged on, when it is not all of them. It must name
 *              probes that exist, or the header would be judged on nothing and still read as present.
 *
 * ⚠️ `X-Content-Type-Options` IS JUDGED ON THE TWO STATIC PROBES ONLY, AND THAT IS THE DECISION RATHER THAN A
 * GAP (`M217`, `R-25dc7ded`; the reasoning is in `AppSecurityHeaders`). `public/.htaccess` sets it because
 * those files never reach PHP. Whether that line also reaches the PHP paths depends on how the vhost hands
 * PHP to `mod_proxy_fcgi`, which no document records, and a PHP response names its own type anyway. So
 * `/up` and the 404 lacking it is not a finding, and the `measured` fixture keeps them without it.
 *
 * Kept as explicit lists rather than a substring match so that a mutation of one directive is a
 * one-token change, which is what makes this gate drivable by `scripts/mutate.php`.
 *
 * ⚠️ `preload` IS FORBIDDEN HERE ON PURPOSE AND IS NOT A STYLE CHOICE. `D54`: it must not be sent at
 * all while the name is a staging host — a preload submission is effectively irreversible on browser
 * timescales, and `max-age=300` exists precisely so a lapsed renewal blocks a tester for five minutes
 * rather than a year.
 */
const STAGING_REQUIRED_HEADERS = [
    'X-Robots-Tag' => [
        'separator' => ',',
        'require' => ['noindex', 'nofollow', 'noarchive'],
        'forbid' => [],
    ],
    'Strict-Transport-Security' => [
        'separator' => ';',
        'require' => ['max-age=300'],
        'forbid' => ['includesubdomains', 'preload'],
    ],
    'X-Content-Type-Options' => [
        'separator' => ',',
        'require' => ['nosniff'],
        'forbid' => [],
        'only' => ['/robots.txt', '/favicon.ico'],
    ],
];

/**
 * The paths probed, in order. `--probes` prints these and the CI fetch step consumes that output, so
 * the list is never duplicated in a workflow file.
 *
 * ⛔ THE SPREAD IS THE POINT, NOT THE COUNT. Two static files Apache serves with no PHP, three PHP
 * routes (one of them outside every group `AppSecurityHeaders` is mounted on), and one 404. A list of
 * six ordinary pages would pass while telling us nothing about the paths that are actually exposed.
 */
const STAGING_PROBES = [
    '/',                      // PHP, 302 to /login
    '/login',                 // PHP, 200, inside the app's own header middleware
    '/up',                    // PHP, 200, OUTSIDE it — the health route carries no app headers
    '/robots.txt',            // static, and the identity anchor below
    '/favicon.ico',           // static
    '/nonexistent-static.txt', // PHP, 404 — an error path is where a header rule is forgotten
];

/** Refuse a probe list trimmed below this. A gate that probes one path is a gate that is nearly blind. */
const STAGING_MIN_PROBES = 4;

/** The probe whose body proves we reached our own site, and the tracked file it must equal. */
const STAGING_IDENTITY_PROBE = '/robots.txt';
const STAGING_IDENTITY_FILE = 'public/robots.txt';

const STAGING_LONG_OPTS = ['help', 'probes', 'captures'];

$argv = $_SERVER['argv'] ?? [];
$arguments = array_slice($argv, 1);

// ── Refuse any unrecognised option, reading $argv rather than getopt().
//    getopt() SILENTLY DISCARDS every long option not in its allowlist and cannot report what it
//    discarded, so a typo'd flag falls straight through to the action.
$captures = null;
$wantProbes = false;

foreach ($arguments as $argument) {
    if (! str_starts_with($argument, '-')) {
        fwrite(STDERR, "staging-headers-judge: unexpected positional argument '{$argument}'.\n\n".staging_usage());

        exit(STAGING_EXIT_CANNOT_MEASURE);
    }

    [$name, $value] = array_pad(explode('=', $argument, 2), 2, null);
    $name = ltrim((string) $name, '-');

    if (! in_array($name, STAGING_LONG_OPTS, true)) {
        fwrite(STDERR, "staging-headers-judge: unrecognised option '{$argument}'.\n\n".staging_usage());

        exit(STAGING_EXIT_CANNOT_MEASURE);
    }

    if ($name === 'captures') {
        $captures = (string) $value;
    }

    if ($name === 'probes') {
        $wantProbes = true;
    }
}

// The --help arm comes AFTER the refusal, so `--help --bogus` refuses rather than exiting 0.
if (in_array('--help', $arguments, true)) {
    fwrite(STDOUT, staging_usage());

    exit(STAGING_EXIT_OK);
}

if ($wantProbes) {
    // ⛔ FULL URLs, NOT PATHS, AND THE HOST IS THE REASON. The CI fetch step consumes this output
    // verbatim, so emitting bare paths would oblige `ci.yml` to carry its own copy of STAGING_HOST —
    // two copies of one fact, free to drift, which is the defect `docs/gate-baselines.md` exists to
    // end for gate numbers and `docs/claims/TEMPLATE.md` for the claim template.
    foreach (STAGING_PROBES as $probe) {
        fwrite(STDOUT, 'https://'.STAGING_HOST.$probe."\n");
    }

    // M283: the other hosts' probes follow Collection's, so captures 1 to 6 keep their meaning.
    foreach (STAGING_OTHER_HOSTS as $host => $spec) {
        foreach ($spec['probes'] as $probe) {
            fwrite(STDOUT, 'https://'.$host.$probe."\n");
        }
    }

    exit(STAGING_EXIT_OK);
}

if ($captures === null || $captures === '') {
    fwrite(STDERR, "staging-headers-judge: --captures=<dir> or --probes is required.\n\n".staging_usage());

    exit(STAGING_EXIT_CANNOT_MEASURE);
}

exit(staging_judge($captures));

/**
 * Judge one directory of captures.
 *
 * The fetch step writes `<n>.headers` and `<n>.body` for the n-th probe, 1-based, in the order
 * `--probes` printed them.
 */
function staging_judge(string $dir): int
{
    // ── The floor comes first. A shrunken probe list must be refused BEFORE anything is judged,
    //    because the judging would otherwise pass and report a smaller, happier number.
    if (count(STAGING_PROBES) < STAGING_MIN_PROBES) {
        return staging_cannot_measure(sprintf(
            'the probe list holds %d path(s), under the floor of %d. A gate that probes fewer paths '.
            'than this is not measuring the coverage it exists to measure.',
            count(STAGING_PROBES),
            STAGING_MIN_PROBES,
        ));
    }

    if (! in_array(STAGING_IDENTITY_PROBE, STAGING_PROBES, true)) {
        return staging_cannot_measure(
            'the identity probe '.STAGING_IDENTITY_PROBE.' is not in the probe list, so nothing can '.
            'prove these responses came from our own site rather than from a portal or a proxy.'
        );
    }

    if (! is_dir($dir)) {
        return staging_cannot_measure("the capture directory is not a directory: {$dir}");
    }

    if (STAGING_REQUIRED_HEADERS === []) {
        return staging_cannot_measure('no header is required, so this judge would pass on anything.');
    }

    // ── The POLICY floor. A malformed or self-contradicting policy must REFUSE rather than judge: a
    //    missing `forbid` key would otherwise be a PHP warning and an empty intersection, which reads
    //    as "nothing forbidden was found" — a green that measured nothing, the D16 family exactly.
    foreach (STAGING_REQUIRED_HEADERS as $header => $policy) {
        if (! isset($policy['separator'], $policy['require'], $policy['forbid'])
            || ! is_string($policy['separator'])
            || $policy['separator'] === ''
            || ! is_array($policy['require'])
            || ! is_array($policy['forbid'])) {
            return staging_cannot_measure(
                "the policy for {$header} is malformed: it needs a non-empty string 'separator' and "
                ."array 'require' and 'forbid' keys. Nothing was judged."
            );
        }

        if ($policy['require'] === []) {
            return staging_cannot_measure(
                "the policy for {$header} requires no directive, so the header's mere presence would "
                .'pass. That is a gate judging nothing.'
            );
        }

        $contradiction = array_intersect($policy['require'], $policy['forbid']);

        if ($contradiction !== []) {
            return staging_cannot_measure(sprintf(
                'the policy for %s both requires and forbids %s, which no response can satisfy.',
                $header,
                implode(', ', $contradiction),
            ));
        }

        // ⛔ `only` NAMING NOTHING REAL WOULD SKIP EVERY PROBE, AND THE HEADER WOULD THEN NEVER APPEAR AMONG
        //    THE FAILURES. That is the same green that measured nothing, reached through a typo in a path.
        if (isset($policy['only'])
            && (! is_array($policy['only'])
                || $policy['only'] === []
                || array_diff($policy['only'], STAGING_PROBES) !== [])) {
            return staging_cannot_measure(
                "the policy for {$header} limits it to probes that are not all in the probe list, so it "
                .'would be judged on fewer paths than it says, or on none. Nothing was judged.'
            );
        }
    }

    // ── M283: the other hosts' declarations are refused before anything is judged, as Collection's are above.
    $otherRefusal = staging_other_hosts_refusal();

    if ($otherRefusal !== null) {
        return staging_cannot_measure($otherRefusal);
    }

    $identity = staging_identity_body();

    if ($identity === null) {
        return staging_cannot_measure(
            'the tracked '.STAGING_IDENTITY_FILE.' could not be read, so the identity of the captured '.
            'responses cannot be established.'
        );
    }

    $measured = 0;
    $failures = [];
    $report = [];

    foreach (STAGING_PROBES as $index => $probe) {
        $n = $index + 1;
        $headerPath = $dir.DIRECTORY_SEPARATOR.$n.'.headers';
        $bodyPath = $dir.DIRECTORY_SEPARATOR.$n.'.body';

        if (! is_file($headerPath)) {
            return staging_cannot_measure(
                "no capture for probe {$n} ({$probe}) at {$headerPath}. curl writes nothing when it ".
                'cannot connect at all, so an absent capture is the outage and not a clean response.'
            );
        }

        $raw = (string) file_get_contents($headerPath);
        $status = staging_status_of($raw);

        if ($status === null) {
            return staging_cannot_measure(
                "the capture for probe {$n} ({$probe}) carries no HTTP status line. This is a shape ".
                'this judge does not understand, and an unrecognised shape is NOT a clean one.'
            );
        }

        if ($status >= 500) {
            return staging_cannot_measure(
                "probe {$n} ({$probe}) answered {$status}. A 5xx says nothing about this site's own ".
                'header policy, so nothing has been judged.'
            );
        }

        if ($probe === STAGING_IDENTITY_PROBE) {
            $body = is_file($bodyPath) ? (string) file_get_contents($bodyPath) : null;

            if ($body !== $identity) {
                return staging_cannot_measure(sprintf(
                    'the body served at %s is not byte-identical to the tracked %s (%d byte(s) served, '.
                    '%d tracked). These responses cannot be attributed to our own site, so nothing has '.
                    'been judged — this is NOT a finding about the header.',
                    $probe,
                    STAGING_IDENTITY_FILE,
                    $body === null ? -1 : strlen($body),
                    strlen($identity),
                ));
            }
        }

        $measured++;
        staging_judge_headers(staging_headers_of($raw), $status, $probe, $probe, array_keys(STAGING_REQUIRED_HEADERS), $failures, $report);
    }

    $floors = [sprintf(
        '%d probe(s) declared, %d measured, %d required header(s) — host %s',
        count(STAGING_PROBES),
        $measured,
        count(STAGING_REQUIRED_HEADERS),
        STAGING_HOST,
    )];

    // ── M283: the portal and iConnect Analytics, numbered on from Collection's captures in `--probes` order.
    $unmeasured = [];
    $n = count(STAGING_PROBES);

    foreach (STAGING_OTHER_HOSTS as $host => $spec) {
        $first = $n + 1;
        $n += count($spec['probes']);
        [$hostMeasured, $why] = staging_judge_other_host($dir, $host, $spec, $first, $failures, $report);

        if ($why !== null) {
            $unmeasured[] = "{$host} — {$why}";
        }

        $floors[] = sprintf(
            '%d probe(s) declared, %d measured, %d required header(s) — host %s',
            count($spec['probes']),
            $hostMeasured,
            count(STAGING_OTHER_HEADERS),
            $host,
        );
    }

    if ($failures !== []) {
        fwrite(STDERR, "staging-headers-judge: BLOCKED — a required header is missing or weakened.\n");

        foreach ($floors as $floor) {
            fwrite(STDERR, 'staging-headers-judge: '.$floor."\n");
        }

        foreach ($failures as $line) {
            fwrite(STDERR, '  - '.$line."\n");
        }

        foreach ($unmeasured as $line) {
            fwrite(STDERR, 'staging-headers-judge: NOT MEASURED, and not judged: '.$line."\n");
        }

        fwrite(STDERR, "staging-headers-judge: X-Robots-Tag and HSTS exist only as vhost configuration on the\n");
        fwrite(STDERR, "                      box, and X-Content-Type-Options on a file comes from public/.htaccess.\n");
        fwrite(STDERR, "                      See docs/deployment-infrastructure.md sections 8.3 and 8.5.\n");

        return STAGING_EXIT_BLOCKED;
    }

    // ⛔ A HOST NOT MEASURED IS EXIT 2 EVEN WHEN EVERY OTHER HOST PASSED. Its headers are unknown, and "unknown" must not
    //    read as "present"; what was judged is still printed, so the run says which half it established.
    if ($unmeasured !== []) {
        foreach ($floors as $floor) {
            fwrite(STDOUT, 'staging-headers-judge: '.$floor."\n");
        }

        foreach ($report as $line) {
            fwrite(STDOUT, '  - '.$line."\n");
        }

        return staging_cannot_measure(implode('; ', $unmeasured).'. The hosts above were judged; this one was not.');
    }

    fwrite(STDOUT, "staging-headers-judge: JUDGED PRESENT on every probe its policy covers.\n");

    foreach ($floors as $floor) {
        fwrite(STDOUT, 'staging-headers-judge: '.$floor."\n");
    }

    foreach ($report as $line) {
        fwrite(STDOUT, '  - '.$line."\n");
    }

    return STAGING_EXIT_OK;
}

/**
 * Judge one response's headers against the named policies, appending to the run's failures and report.
 *
 * `$probe` is the path an `only` list names, and `$label` how the line names the response. They differ on the other
 * hosts, whose lines carry the host. An `only` policy is never passed here for them: STAGING_OTHER_HEADERS refuses one.
 *
 * @param  array<string, string>  $headers
 * @param  list<string>  $names
 * @param  list<string>  $failures
 * @param  list<string>  $report
 */
function staging_judge_headers(array $headers, int $status, string $probe, string $label, array $names, array &$failures, array &$report): void
{
    foreach ($names as $header) {
        $policy = STAGING_REQUIRED_HEADERS[$header];

        if (isset($policy['only']) && ! in_array($probe, $policy['only'], true)) {
            continue;
        }

        $value = $headers[strtolower($header)] ?? null;

        if ($value === null) {
            $failures[] = "{$label} — {$header} is ABSENT (HTTP {$status})";

            continue;
        }

        $present = array_map(
            static fn (string $part): string => strtolower(trim($part)),
            explode($policy['separator'], $value),
        );

        $missing = array_values(array_diff($policy['require'], $present));
        $forbidden = array_values(array_intersect($policy['forbid'], $present));

        // ⛔ MISSING AND FORBIDDEN ARE REPORTED SEPARATELY AND NEITHER SHORT-CIRCUITS THE OTHER. A
        //    response carrying `max-age=60; preload` is wrong twice, for two unrelated reasons, and
        //    collapsing them into one line sends the reader to fix one and re-run into the other.
        if ($missing !== []) {
            $failures[] = "{$label} — {$header} is '{$value}', missing ".implode(', ', $missing);
        }

        if ($forbidden !== []) {
            $failures[] = "{$label} — {$header} is '{$value}', FORBIDDEN directive(s) present: "
                .implode(', ', $forbidden);
        }

        if ($missing === [] && $forbidden === []) {
            $report[] = "{$label} — {$header}: {$value}";
        }
    }
}

/**
 * Why STAGING_OTHER_HOSTS cannot be judged as declared, or null when it can (M283).
 */
function staging_other_hosts_refusal(): ?string
{
    if (STAGING_OTHER_HEADERS === []) {
        return 'STAGING_OTHER_HEADERS names no header, so the portal and iConnect Analytics would pass on anything.';
    }

    foreach (STAGING_OTHER_HEADERS as $header) {
        if (! isset(STAGING_REQUIRED_HEADERS[$header])) {
            return "STAGING_OTHER_HEADERS names {$header}, which has no policy in STAGING_REQUIRED_HEADERS. Nothing was judged.";
        }

        // ⛔ An `only` list names Collection's paths. On another host it would skip every probe, and the header would
        //    never appear among the failures: the green that measured nothing, reached through a shared policy.
        if (isset(STAGING_REQUIRED_HEADERS[$header]['only'])) {
            return "STAGING_OTHER_HEADERS names {$header}, whose policy is limited to Collection's paths. Nothing was judged.";
        }
    }

    foreach (STAGING_OTHER_HOSTS as $host => $spec) {
        $probes = $spec['probes'] ?? [];

        if (! is_array($probes) || count($probes) < STAGING_OTHER_MIN_PROBES) {
            return sprintf(
                'the probe list for %s holds %d path(s), under the floor of %d. Nothing was judged.',
                $host,
                is_array($probes) ? count($probes) : 0,
                STAGING_OTHER_MIN_PROBES,
            );
        }

        $identity = $spec['identity'] ?? null;

        if (! is_array($identity) || ! in_array($identity['probe'] ?? null, $probes, true)) {
            return "the identity probe for {$host} is not in its probe list, so nothing can prove its responses came "
                .'from this box rather than from a portal or a proxy. Nothing was judged.';
        }

        $byBody = isset($identity['file']);
        $byRedirect = isset($identity['status'], $identity['location']);

        if ($byBody === $byRedirect) {
            return "the identity of {$host} must be EITHER a tracked file its probe serves byte for byte OR a status and "
                .'an exact Location. Nothing was judged.';
        }

        if ($byBody && staging_tracked_body((string) $identity['file']) === null) {
            return "the tracked {$identity['file']} that proves {$host}'s identity could not be read. Nothing was judged.";
        }
    }

    return null;
}

/**
 * Judge one other host, from capture `$first` on. Its failures and report join the run's only when the host was
 * measured whole; otherwise the reason it was not is returned and nothing of it is judged.
 *
 * @param  array{probes: list<string>, identity: array<string, mixed>}  $spec
 * @param  list<string>  $failures
 * @param  list<string>  $report
 * @return array{0: int, 1: ?string} probes measured, and why the host was not measured
 */
function staging_judge_other_host(string $dir, string $host, array $spec, int $first, array &$failures, array &$report): array
{
    $captures = [];

    foreach ($spec['probes'] as $offset => $probe) {
        $n = $first + $offset;
        $headerPath = $dir.DIRECTORY_SEPARATOR.$n.'.headers';

        if (! is_file($headerPath)) {
            return [0, "no capture for probe {$n} ({$probe}) at {$headerPath}; an absent capture is the outage"];
        }

        $raw = (string) file_get_contents($headerPath);
        $status = staging_status_of($raw);

        if ($status === null) {
            return [0, "the capture for probe {$n} ({$probe}) carries no HTTP status line"];
        }

        if ($status >= 500) {
            return [0, "probe {$n} ({$probe}) answered {$status}, which says nothing about the vhost's own headers"];
        }

        $captures[] = ['n' => $n, 'probe' => $probe, 'raw' => $raw, 'status' => $status];
    }

    // ── Identity before any judging: a response that is not this box's says nothing about its configuration.
    $identity = $spec['identity'];

    foreach ($captures as $capture) {
        if ($capture['probe'] !== $identity['probe']) {
            continue;
        }

        if (isset($identity['file'])) {
            $bodyPath = $dir.DIRECTORY_SEPARATOR.$capture['n'].'.body';
            $body = is_file($bodyPath) ? (string) file_get_contents($bodyPath) : null;
            $tracked = (string) staging_tracked_body((string) $identity['file']);

            if ($body !== $tracked) {
                return [0, sprintf(
                    'the body served at %s is not byte-identical to the tracked %s (%d byte(s) served, %d tracked), so '
                    .'these responses cannot be attributed to this box',
                    $identity['probe'],
                    $identity['file'],
                    $body === null ? -1 : strlen($body),
                    strlen($tracked),
                )];
            }
        } else {
            $location = staging_headers_of($capture['raw'])['location'] ?? null;

            if ($capture['status'] !== $identity['status'] || $location !== $identity['location']) {
                return [0, sprintf(
                    '%s answered %d to %s, not %d to %s, so these responses cannot be attributed to this box\'s vhost',
                    $identity['probe'],
                    $capture['status'],
                    $location ?? 'nowhere',
                    $identity['status'],
                    $identity['location'],
                )];
            }
        }
    }

    foreach ($captures as $capture) {
        staging_judge_headers(
            staging_headers_of($capture['raw']),
            $capture['status'],
            $capture['probe'],
            $host.$capture['probe'],
            STAGING_OTHER_HEADERS,
            $failures,
            $report,
        );
    }

    return [count($captures), null];
}

/** A tracked file's bytes, by its repository path, or null when it cannot be read. */
function staging_tracked_body(string $relative): ?string
{
    $path = dirname(__DIR__).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);

    if (! is_file($path)) {
        return null;
    }

    $body = file_get_contents($path);

    return $body === false ? null : $body;
}

/** The tracked identity file's bytes, or null when it cannot be read. */
function staging_identity_body(): ?string
{
    return staging_tracked_body(STAGING_IDENTITY_FILE);
}

/** The status code of a capture, or null when it carries no status line at all. */
function staging_status_of(string $raw): ?int
{
    foreach (preg_split('/\R/u', $raw) ?: [] as $line) {
        if (preg_match('#^HTTP/[0-9.]+\s+([0-9]{3})#', trim($line), $m) === 1) {
            return (int) $m[1];
        }
    }

    return null;
}

/**
 * The headers of a capture, keyed lower-case.
 *
 * A repeated header keeps the LAST value, which is what a client sees for the single-valued headers
 * this judge reads.
 *
 * @return array<string, string>
 */
function staging_headers_of(string $raw): array
{
    $headers = [];

    foreach (preg_split('/\R/u', $raw) ?: [] as $line) {
        if (! str_contains($line, ':')) {
            continue;
        }

        [$name, $value] = explode(':', $line, 2);
        $name = strtolower(trim($name));

        if ($name === '' || str_starts_with($line, ' ') || str_starts_with($line, "\t")) {
            continue;
        }

        $headers[$name] = trim($value);
    }

    return $headers;
}

/** Refuse loudly. Exit 2 is never a pass — a judge that never saw the responses has judged nothing. */
function staging_cannot_measure(string $why): int
{
    fwrite(STDERR, "staging-headers-judge: CANNOT MEASURE — {$why}\n");
    fwrite(STDERR, "staging-headers-judge: this is exit 2 and NOT a pass. Nothing was judged, so nothing\n");
    fwrite(STDERR, "                      about the testing site's headers has been established.\n");

    return STAGING_EXIT_CANNOT_MEASURE;
}

function staging_usage(): string
{
    $headers = implode(', ', array_keys(STAGING_REQUIRED_HEADERS));

    return "Usage: php scripts/staging-headers-judge.php --probes\n".
        "       php scripts/staging-headers-judge.php --captures=<dir>\n\n".
        'Judges responses already captured from '.STAGING_HOST.". It does NOT fetch: fetching and\n".
        "judging are separate steps precisely because an unreachable box and a missing header must\n".
        "not be the same red.\n\n".
        "  --probes           print the URLs to fetch, one per line, in capture order\n".
        "  --captures=<dir>   judge <dir>/<n>.headers and <dir>/<n>.body for the n-th probe\n\n".
        "  0  judged, and every required header is present on every probe its policy covers ({$headers})\n".
        "  1  a required header is missing or weakened — the merge is blocked\n".
        "  2  the responses were never obtained, so NOTHING was judged\n\n".
        "See the block at the top of this file for why exit 2 exists, why the recognition test is\n".
        "positive, and why no content-hashed path may ever be a probe.\n";
}
