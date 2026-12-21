<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Form;
use App\Models\FormVersion;
use App\Support\Api\ApiErrorResponse;
use App\Support\Attachments\InlineAttachmentResponse;
use App\Support\Forms\VersionContentImages;
use Symfony\Component\HttpFoundation\Response;

// M297 (`R-0924ab3b`): the signed-in read of a note's image, the address each sync-manifest `media_refs` entry names.
// The guest route needs a share token a sync client does not hold. The route carries `ability:read:forms` and
// `can:view,form` and binds {version} to {form}, like `forms/{form}/versions/{version}`; what is served is exactly
// what `VersionContentImages::servable()` lists, and every other case is one enveloped 404 that says nothing about
// what exists. These notes sit outside the docblock because Scramble publishes it.
final class FormVersionContentImageController extends Controller
{
    /**
     * Read one image a note in this form version shows.
     *
     * The image must be named by a note in the version, belong to the form, and have passed its virus check.
     */
    public function show(Form $form, FormVersion $version, string $image): Response
    {
        $attachment = VersionContentImages::find($version, $image);

        if ($attachment === null) {
            return ApiErrorResponse::make(404, 'image_not_found', 'This image is not available.');
        }

        $response = InlineAttachmentResponse::for($attachment);
        // An id never names different bytes, and a device keeps its own copy for offline use.
        $response->headers->set('Cache-Control', 'private, max-age=86400');

        return $response;
    }
}
