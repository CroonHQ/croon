<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Application;
use Croon\Auth\ApiTokenRepository;
use Croon\Auth\Authenticator;
use Croon\Paths;
use GdImage;
use LogicException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * Files for the media library's tests, made with GD so no binary fixture is
 * committed, and uploads through the chunked upload endpoint.
 */
final class MediaFiles
{
    /**
     * A JPEG of `$width` × `$height`: its left half red, its right half blue.
     */
    public static function jpeg(int $width = 64, int $height = 48): string
    {
        return self::encode(self::image($width, $height), 'jpeg');
    }

    public static function png(int $width = 64, int $height = 48): string
    {
        return self::encode(self::image($width, $height), 'png');
    }

    /**
     * A small PNG whose header claims `$width` × `$height`: as large as an
     * image too large to process looks to a server that never decodes it.
     */
    public static function pngClaiming(int $width, int $height): string
    {
        $png = self::png(4, 4);
        $header = 'IHDR' . pack('NN', $width, $height) . substr($png, 24, 5);

        return substr($png, 0, 12) . $header . pack('N', crc32($header)) . substr($png, 33);
    }

    public static function webp(int $width = 64, int $height = 48): string
    {
        return self::encode(self::image($width, $height), 'webp');
    }

    /**
     * A JPEG carrying an EXIF block with `$orientation` and a camera's GPS
     * position, and a comment, as phones write them.
     */
    public static function jpegWithMetadata(int $orientation, int $width = 64, int $height = 48): string
    {
        $jpeg = self::jpeg($width, $height);
        // A big-endian TIFF block: orientation, and a GPS pointer whose data is the text below.
        $tiff = "MM\0\x2A" . pack('N', 8) . pack('n', 2)
            . pack('nnN', 0x0112, 3, 1) . pack('nn', $orientation, 0)
            . pack('nnNN', 0x8825, 4, 1, 38)
            . pack('N', 0)
            . 'GPSLatitude 41.3874 GPSLongitude 2.1686';
        $exif = "Exif\0\0" . $tiff;
        $comment = 'Taken by Ada Lovelace at home';

        return "\xFF\xD8"
            . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif
            . "\xFF\xFE" . pack('n', strlen($comment) + 2) . $comment
            . substr($jpeg, 2);
    }

    /**
     * A PNG with a text chunk naming its author and an EXIF chunk.
     */
    public static function pngWithMetadata(): string
    {
        $png = self::png();
        $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

        // After the signature and the IHDR chunk (8 + 25 bytes).
        return substr($png, 0, 33)
            . $chunk('tEXt', "Author\0Ada Lovelace")
            . $chunk('eXIf', "MM\0\x2A" . pack('N', 8) . 'GPSLatitude')
            . substr($png, 33);
    }

    /**
     * A ZIP archive of `$entries` (name → content), its `mimetype` entry
     * stored uncompressed as OpenDocument files keep it, made with the zip
     * extension (tests that use it skip without it).
     *
     * @param  array<mixed>  $entries  strings by name, as test datasets give them
     */
    public static function zip(array $entries): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'zip');
        $archive = new ZipArchive();
        $archive->open($path, ZipArchive::OVERWRITE);

        foreach ($entries as $name => $content) {
            $archive->addFromString((string) $name, is_string($content) ? $content : '');

            if ($name === 'mimetype') {
                $archive->setCompressionName($name, ZipArchive::CM_STORE);
            }
        }

        $archive->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    /**
     * Uploads `$bytes` in chunks of `$chunkBytes` as the actor behind
     * `$credentials`, and returns the upload's ID.
     */
    public static function upload(Paths $paths, string $credentials, string $name, string $bytes, int $chunkBytes = 2_097_152): string
    {
        $started = self::send($paths, $credentials, 'POST', '/api/admin/uploads', json: ['name' => $name, 'size' => strlen($bytes)]);
        $id = json($started, 'upload.id');

        if (! is_string($id) || $chunkBytes < 1) {
            throw new LogicException('The upload did not start: ' . $started->getContent());
        }

        foreach (str_split($bytes, $chunkBytes) as $index => $chunk) {
            $response = self::chunk($paths, $credentials, $id, $index * $chunkBytes, $chunk);

            if ($response->getStatusCode() !== 200) {
                throw new LogicException('A chunk was refused: ' . $response->getContent());
            }
        }

        return $id;
    }

    /**
     * Sends one chunk of an upload, as a multipart form.
     */
    public static function chunk(Paths $paths, string $credentials, string $id, int $offset, string $bytes): Response
    {
        $file = tempnam(sys_get_temp_dir(), 'chunk');
        file_put_contents((string) $file, $bytes);

        try {
            return self::send($paths, $credentials, 'POST', "/api/admin/uploads/{$id}", form: ['offset' => (string) $offset], files: [
                'chunk' => new UploadedFile((string) $file, 'blob', 'application/octet-stream', test: true),
            ]);
        } finally {
            if (is_file((string) $file)) {
                unlink((string) $file);
            }
        }
    }

    /**
     * Uploads a file and adds it to the library; returns the operation's response.
     *
     * @param  array<string, mixed>  $input  more input for `assets.create`
     */
    public static function create(Paths $paths, string $credentials, string $name, string $bytes, array $input = []): Response
    {
        return operation($paths, $credentials, 'assets.create', ['upload' => self::upload($paths, $credentials, $name, $bytes)] + $input);
    }

    /**
     * Creates an asset that must be accepted, and returns its ID.
     */
    public static function asset(Paths $paths, string $credentials, string $name, string $bytes): string
    {
        $response = self::create($paths, $credentials, $name, $bytes, ['allowDuplicate' => true]);

        return jsonText($response, 'asset.id');
    }

    /**
     * A request to the upload endpoint, with a session cookie or an API token.
     *
     * @param  array<string, mixed>|null  $json
     * @param  array<string, string>  $form
     * @param  array<string, UploadedFile>  $files
     */
    public static function send(Paths $paths, string $credentials, string $method, string $uri, ?array $json = null, array $form = [], array $files = []): Response
    {
        $isToken = str_starts_with($credentials, ApiTokenRepository::SECRET_PREFIX);
        $request = Request::create(
            $uri,
            $method,
            $form,
            $isToken ? [] : [Authenticator::SESSION_COOKIE => $credentials],
            $files,
            $isToken ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $credentials] : [],
            $json === null ? null : json_encode($json, JSON_THROW_ON_ERROR),
        );

        if ($json !== null) {
            $request->headers->set('Content-Type', 'application/json');
        }

        return (new Application(testContainer($paths)))->handle($request);
    }

    private static function image(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));

        if ($image === false) {
            throw new LogicException('GD could not create an image.');
        }

        imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height, (int) imagecolorallocate($image, 220, 20, 20));
        imagefilledrectangle($image, intdiv($width, 2), 0, $width, $height, (int) imagecolorallocate($image, 20, 20, 220));

        return $image;
    }

    private static function encode(GdImage $image, string $format): string
    {
        ob_start();
        match ($format) {
            'jpeg' => imagejpeg($image, null, 90),
            'png' => imagepng($image),
            default => imagewebp($image, null, 90),
        };

        return (string) ob_get_clean();
    }
}
