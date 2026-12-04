<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| public/.htaccess ships unproved, and says so (M261, R-0cf250fa).
|--------------------------------------------------------------------------
| Only the testing box's Apache reads `public/.htaccess`. The local stack is nginx, CI's E2E job runs
| `php artisan serve`, and `DeployMaintenanceGuardTest.php` already records that no Apache exists here
| to assert against. From outside, `scripts/staging-headers-judge.php` judges only the file's
| `X-Content-Type-Options` block, on two static files, and asserts no status: with the front-controller
| rule broken, every page would be Apache's own 404 and the judge would still pass.
|
| So nothing can prove a change to the rewrite rules, and two rows have each declined an arm because of
| it. What this file CAN do is make the fact impossible to miss:
|
|   (1) the file opens with a header that says so, and every path that header names still exists;
|   (2) the directive lines are pinned, so a change to them fails here until someone updates the pin
|       on purpose, having tried the change against an Apache first.
|
| ⚠️ THIS PROVES NOTHING ABOUT HOW APACHE READS THE FILE. It is a tripwire, not a test of behaviour.
| Comments and blank lines are outside the pin, and so is indentation, because none of them changes
| what Apache does.
*/

/** sha256 of the directive lines, trimmed, comments and blanks dropped, joined with "\n". */
const HTACCESS_DIRECTIVES_SHA256 = '66190543fc4a091e7fd1b147ff0cdd815bc4c719e28a163b64b31b642c837a25'; // gitleaks:allow (a checksum of a public file; R-df832ba9)

/**
 * The file's lines. Split on the two line endings by name, never on the regex newline class.
 *
 * @return list<string>
 */
function htaccessLines(): array
{
    $text = file_get_contents(base_path('public/.htaccess'));

    expect($text)->toBeString()->not->toBe('');

    return explode("\n", str_replace("\r\n", "\n", (string) $text));
}

it('opens with a header that says no gate exercises its rewrite rules, naming paths that exist', function (): void {
    $header = [];

    foreach (htaccessLines() as $line) {
        if (! str_starts_with($line, '#')) {
            break;
        }

        $header[] = $line;
    }

    expect($header)->not->toBeEmpty('public/.htaccess must open with its header, before the first directive.');

    $text = implode("\n", $header);

    foreach (['SHIPS UNPROVED', 'AllowOverride All', 'php artisan serve', 'tests/Feature/Deploy/HtaccessUnprovedTest.php'] as $phrase) {
        expect($text)->toContain($phrase);
    }

    preg_match_all('~\b(?:docker|scripts|tests)/[A-Za-z0-9_./-]+\.(?:conf|php)\b~', $text, $matches);

    expect($matches[0])->toContain('docker/nginx/default.conf', 'scripts/staging-headers-judge.php');

    foreach ($matches[0] as $path) {
        expect(file_exists(base_path($path)))->toBeTrue("the header names {$path}, which does not exist");
    }
});

it('pins the directives, so a change to them stops here until it has been tried on an Apache', function (): void {
    $directives = [];

    foreach (htaccessLines() as $line) {
        $line = trim($line);

        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        $directives[] = $line;
    }

    expect(hash('sha256', implode("\n", $directives)))->toBe(
        HTACCESS_DIRECTIVES_SHA256,
        'public/.htaccess changed its directives. No gate runs them (its header says why): try the change '.
        'against an Apache, the testing box, then update HTACCESS_DIRECTIVES_SHA256 in this file.',
    );
});
