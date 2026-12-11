<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\CmsBundle\Upload;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * What may be uploaded to the admin, in one place: the editor's upload endpoints, the file and image fields of the forms (also the nested ones of the content types) and the
 * subscriber that stores a content entry use the same limits of the media type, the extension, the bytes and the pixels.
 */
final class UploadPolicy
{
    /** Pictures a browser shows (an SVG can carry a script, so it is not one of them). */
    public const array IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/avif', 'image/gif'];
    public const array IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'avif', 'gif'];

    /** Documents (not executables, not scripts, not markup a browser would run). */
    public const array FILE_TYPES = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'text/plain',
        'text/csv',
        'application/zip',
    ];
    public const array FILE_EXTENSIONS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'odt', 'ods', 'txt', 'csv', 'zip'];

    public const string MAX_SIZE = '10M';

    /** A decoded picture takes about 4 bytes a pixel: 25 megapixels are 100 MB of memory for the image library. */
    public const int MAX_PIXELS = 25_000_000;

    public static function image(): Image
    {
        return new Image(
            maxSize: self::MAX_SIZE,
            mimeTypes: self::IMAGE_TYPES,
            maxPixels: self::MAX_PIXELS,
            detectCorrupted: true,
            extensions: self::IMAGE_EXTENSIONS,
        );
    }

    /**
     * @param list<string> $mimeTypes  the media types of the field; none: every type this policy knows (documents and pictures)
     * @param list<string> $extensions the extensions of the field; none: those of the types above
     */
    public static function file(array $mimeTypes = [], array $extensions = []): File
    {
        return new File(
            maxSize: self::MAX_SIZE,
            mimeTypes: [] !== $mimeTypes ? $mimeTypes : [...self::FILE_TYPES, ...self::IMAGE_TYPES],
            extensions: [] !== $extensions ? $extensions : ([] !== $mimeTypes ? [] : [...self::FILE_EXTENSIONS, ...self::IMAGE_EXTENSIONS]),
        );
    }

    /**
     * The first violation of an upload that comes without a field to say what it is (a stored content entry): a picture is checked as a picture, anything else as a document.
     */
    public static function violation(ValidatorInterface $validator, UploadedFile $file): ?string
    {
        $mime = (string) $file->getMimeType();
        $constraint = \str_starts_with($mime, 'image/') ? self::image() : self::file();
        $violations = $validator->validate($file, $constraint);

        return \count($violations) > 0 ? (string) $violations->get(0)->getMessage() : null;
    }
}
