<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The log-out page a browser can open (M277, `R-57dc6d64`, `D242` A).
 *
 * iConnect Analytics lives on its own host, so its "Log out" can no longer POST to Collection's `/logout`: that
 * form would carry no Collection CSRF token. It links here instead, and the page's one button sends Fortify's
 * ordinary `POST /logout`, which ends the session and clears the shared sign-in pass (see the Logout listener in
 * FortifyServiceProvider).
 *
 * ⚠️ OPENING THIS PAGE SIGNS NOBODY OUT, AND MUST NOT. A browser can be made to GET any address (a prefetch, an
 * image tag, a pasted link), so the GET only renders the question. The signed-in person's email reaches the page
 * through the shared `auth.user` prop; nothing else is needed.
 */
final class SignOutPageController extends Controller
{
    public function __invoke(): Response
    {
        return Inertia::render('auth/SignOut');
    }
}
