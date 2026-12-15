<?php
declare(strict_types=1);

namespace App\Services\FileConverter\Handlers;

use App\Services\FileConverter\Exception\ConversionFailedException;
use App\Services\Storage\Values\FileCollection;
use App\Services\Storage\Values\FileReference;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mime\MimeTypes;

class DoclingConverter extends AbstractFileConverter
{
    public static function isValidConfig(array $config): bool
    {
        return isset($config['api_url'])
            && is_string($config['api_url'])
            && filter_var($config['api_url'], FILTER_VALIDATE_URL);
    }

    public function convert(FileReference $file): FileCollection
    {
        $response = Http::timeout($this->getRequestTimeout())
            ->acceptJson()
            ->attach(
                'files',
                $file->getStream(),
                $file->getOriginalFilename()
            )
            ->post(
                rtrim($this->config['api_url'], '/') . '/v1/convert/file',
                $this->buildConversionOptions()
            );

        if (!$response->successful()) {
            throw ConversionFailedException::forFailedResponse($this, $response);
        }

        $result = $response->json();

        if (!is_array($result)) {
            throw ConversionFailedException::forString(
                $this,
                'Docling returned a non-JSON or unexpected response body'
            );
        }

        $status = $result['status'] ?? null;
        if (is_string($status) && $status !== '' && $status !== 'success') {
            throw ConversionFailedException::forString(
                $this,
                sprintf(
                    'Docling reported status "%s": %s',
                    $status,
                    $this->describeErrors($result)
                )
            );
        }

        $markdown = $result['document']['md_content'] ?? null;

        if (!is_string($markdown) || trim($markdown) === '') {
            $errors = $result['errors'] ?? [];
            if (is_array($errors) && $errors !== []) {
                throw ConversionFailedException::forString(
                    $this,
                    'Docling returned no markdown: ' . $this->describeErrors($result)
                );
            }

            return new FileCollection();
        }

        return new FileCollection(
            FileReference::fromContent(
                originalFilename: pathinfo(
                    $file->getOriginalFilename(),
                    PATHINFO_FILENAME
                ) . '.md',
                content: $markdown,
            )
        );
    }

    /**
     * Produce a short, safe diagnostic string from Docling's error array.
     *
     * @param array<string, mixed> $result
     */
    private function describeErrors(array $result): string
    {
        $errors = $result['errors'] ?? null;
        if (!is_array($errors) || $errors === []) {
            return 'no error details returned';
        }

        $messages = [];
        foreach ($errors as $error) {
            if (!is_array($error)) {
                continue;
            }

            $message = $error['error_message'] ?? null;
            if (is_string($message) && $message !== '') {
                $messages[] = $message;
            }
        }

        return $messages === []
            ? 'no error details returned'
            : implode('; ', array_slice($messages, 0, 3));
    }

    /**
     * Builds the multipart options sent to `POST /v1/convert/file`.
     *
     * The `standard` pipeline runs layout analysis and then OCR. When an
     * `ocr_preset` is configured (for example the remote `alias_ocr` preset
     * registered in docling-serve), it is sent explicitly so the server does
     * not fall back to its local `auto` OCR engine.
     *
     * The `vlm` pipeline replaces layout + OCR entirely. In that mode no OCR
     * preset is sent; the VLM preset is selected instead.
     *
     * @return array<string, string>
     */
    private function buildConversionOptions(): array
    {
        $options = ['to_formats' => 'md'];

        $pipeline = $this->config['pipeline'] ?? 'standard';
        if (!is_string($pipeline) || $pipeline === '' || $pipeline === 'standard') {
            $options['do_pdf_heading_hierarchy'] = 'true';

            $ocrPreset = $this->config['ocr_preset'] ?? null;
            if (is_string($ocrPreset) && $ocrPreset !== '') {
                $options['ocr_preset'] = $ocrPreset;
            }

            return $options;
        }

        $options['pipeline'] = $pipeline;

        if ($pipeline === 'vlm') {
            $preset = $this->config['vlm_preset'] ?? null;
            $options['vlm_pipeline_preset'] =
                is_string($preset) && $preset !== '' ? $preset : 'default';
        }

        return $options;
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function getAllowedMimeTypes(): array
    {
        $mime = new MimeTypes();

        return array_values(array_unique([
            ...$mime->getMimeTypes('pdf'),
            ...$mime->getMimeTypes('docx'),
            ...$mime->getMimeTypes('pptx'),
            ...$mime->getMimeTypes('xlsx'),
            ...$mime->getMimeTypes('html'),
            ...$mime->getMimeTypes('htm'),
            ...$mime->getMimeTypes('md'),
            ...$mime->getMimeTypes('csv'),
            ...$mime->getMimeTypes('png'),
            ...$mime->getMimeTypes('jpg'),
            ...$mime->getMimeTypes('jpeg'),
            ...$mime->getMimeTypes('tiff'),
            ...$mime->getMimeTypes('tif'),
            ...$mime->getMimeTypes('bmp'),
            ...$mime->getMimeTypes('webp'),
        ]));
    }
}
