<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\CmsBundle\Controller;

use ChamberOrchestra\CmsBundle\Upload\UploadPolicy;
use ChamberOrchestra\FileBundle\NamingStrategy\HashingNamingStrategy;
use ChamberOrchestra\FileBundle\Storage\StorageResolver;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The upload of media for the editor (`wysiwyg`): the file goes to the default storage of the file bundle under a hashed name, the answer is `{"location": "<uri>"}` (or
 * `{"error": "<text>"}` with 422). The application imports the controller where it wants it (`/abc` is for administrators), under the route name
 * `cms_upload_image`; `WysiwygType` offers the upload when that route exists.
 */
#[Route('/upload', name: 'cms_upload_')]
final class UploadController extends AbstractController
{
    /** The CSRF token of the uploads: the field `_token` or the header `X-CSRF-Token` of the request (the editor gets it as `data-wysiwyg-token`). */
    public const string CSRF_TOKEN_ID = 'cms_upload';

    /** @deprecated the limits are in {@see UploadPolicy} (shared with the form fields and the storing of content entries) */
    public const array IMAGE_TYPES = UploadPolicy::IMAGE_TYPES;
    /** @deprecated see {@see UploadPolicy} */
    public const array FILE_TYPES = UploadPolicy::FILE_TYPES;
    /** @deprecated see {@see UploadPolicy} */
    public const array FILE_EXTENSIONS = UploadPolicy::FILE_EXTENSIONS;
    /** @deprecated see {@see UploadPolicy} */
    public const string MAX_SIZE = UploadPolicy::MAX_SIZE;

    #[Route('/image', name: 'image', methods: ['POST'])]
    public function image(Request $request, StorageResolver $storages, HashingNamingStrategy $strategy, ValidatorInterface $validator): JsonResponse
    {
        if (null !== $denied = $this->denyUnlessCsrfValid($request)) {
            return $denied;
        }

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            return new JsonResponse(['error' => 'No file.'], 422);
        }

        $violations = $validator->validate($file, UploadPolicy::image());
        if (\count($violations) > 0) {
            return new JsonResponse(['error' => (string) $violations->get(0)->getMessage()], 422);
        }

        $storage = $storages->get('default');

        return new JsonResponse(['location' => $storage->resolveUri($storage->upload($file, $strategy, 'editor'))]);
    }

    /**
     * A plain file (a price list, a datasheet): the same storage and answer; the link to it is what the editor inserts.
     */
    #[Route('/file', name: 'file', methods: ['POST'])]
    public function document(Request $request, StorageResolver $storages, HashingNamingStrategy $strategy, ValidatorInterface $validator): JsonResponse
    {
        if (null !== $denied = $this->denyUnlessCsrfValid($request)) {
            return $denied;
        }

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            return new JsonResponse(['error' => 'No file.'], 422);
        }

        if (!\in_array(\strtolower($file->getClientOriginalExtension()), UploadPolicy::FILE_EXTENSIONS, true)) {
            return new JsonResponse(['error' => 'This kind of file is not accepted.'], 422);
        }

        $violations = $validator->validate($file, UploadPolicy::file(UploadPolicy::FILE_TYPES, UploadPolicy::FILE_EXTENSIONS));
        if (\count($violations) > 0) {
            return new JsonResponse(['error' => (string) $violations->get(0)->getMessage()], 422);
        }

        $storage = $storages->get('default');

        return new JsonResponse(['location' => $storage->resolveUri($storage->upload($file, $strategy, 'files')), 'name' => $file->getClientOriginalName()]);
    }

    /** A request without a valid token stores nothing: it is answered before the file is looked at. */
    private function denyUnlessCsrfValid(Request $request): ?JsonResponse
    {
        $token = $request->request->has('_token') ? $request->request->getString('_token') : (string) $request->headers->get('X-CSRF-Token', '');

        return $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $token) ? null : new JsonResponse(['error' => 'Invalid CSRF token.'], 403);
    }
}
