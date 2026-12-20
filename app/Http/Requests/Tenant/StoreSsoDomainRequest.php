<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant;

use App\Rules\ClaimableDomain;
use App\Services\Sso\SsoDomainService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/**
 * Claim an email domain for single sign-on from `/settings/sso` (M293, `R-387dd26e` — ADR-0016 §D34).
 *
 * ⚠️ NOT {@see ClaimableDomain}, AND THE DIFFERENCE IS WHAT THE DOMAIN IS FOR. That rule guards a HOST this
 * platform will serve: it refuses the platform's own domains and any name another workspace has claimed,
 * because `domains` is the table that decides which workspace a request is. An email domain is served by
 * nothing here. It only answers whether this workspace's identity provider may vouch for an address in it,
 * `sso_verified_domains` is unique per workspace rather than globally, and proof is a TXT record only the
 * domain's own controller can publish. So this checks the SHAPE of a domain name and nothing else.
 *
 * Normalised before validation the way {@see SsoDomainService} normalises it, plus one more step: an admin asked
 * for "the part after the @" will often type the @ too.
 */
final class StoreSsoDomainRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $value = $this->input('domain');

        if (is_string($value)) {
            $this->merge(['domain' => rtrim(Str::lower(ltrim(trim($value), '@')), '.')]);
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            // The ClaimableDomain shape: labels of letters, digits and inner hyphens, and a top-level label of
            // letters. A bare label, an IP address and anything with a scheme, a path or an @ fail it.
            'domain' => ['required', 'string', 'max:253', 'regex:/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'domain.regex' => 'Enter the part of your email addresses after the @, such as example.org.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['domain' => 'email domain'];
    }

    /** The validated domain, already normalised. */
    public function emailDomain(): string
    {
        return $this->string('domain')->toString();
    }
}
