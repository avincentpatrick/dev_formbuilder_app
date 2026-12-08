<?php

declare(strict_types=1);

use App\Exceptions\Entitlements\FeatureGateException;
use Database\Seeders\Data\PlanCatalog;

/*
| M266 (`R-b510ae07`) — a plan refusal names every feature in words. ADR-0011 §D9's rule is that a 402 body never
| renders a raw snake_case key, and `FeatureGateException::forKey()` falls back to the key itself. Before this file
| that rule was held one arm at a time (`sso_saml` in `AssignableRolesTest`), so three snake_case keys a route
| gates — `save_and_resume`, `ocr_single` and `custom_domain` — reached testers as "Your plan doesn't include
| save_and_resume." The catalog is the authority on which keys exist, so the guard reads it rather than a list.
*/

it('names every catalog feature in a plan refusal, never by its raw key', function (string $key): void {
    // No underscore, rather than "not the key": a one-word key (`webhooks`) is already its own plain name, and
    // the fallback only ever harms a snake_case one.
    $message = FeatureGateException::forKey($key)->getMessage();

    expect($message)->not->toContain('_')
        ->and(FeatureGateException::forKey($key)->feature())->toBe($key);
})->with(PlanCatalog::FEATURE_KEYS);

it('reads a catalog that holds the keys the routes gate', function (): void {
    // The dataset above would pass vacuously over an empty or renamed constant.
    expect(PlanCatalog::FEATURE_KEYS)->toContain('save_and_resume', 'ocr_single', 'branding', 'custom_domain');
});
