<?php
declare(strict_types=1);

namespace Tests\Unit\Services\FileConverter\Handlers;

use App\Services\FileConverter\Exception\ConversionFailedException;
use App\Services\FileConverter\Handlers\DoclingConverter;
use App\Services\Storage\Values\FileReference;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

#[CoversClass(DoclingConverter::class)]
class DoclingConverterTest extends TestCase
{
    private const API_URL = 'http://docling.test';

    // =========================================================================
    // Helpers
    // =========================================================================

    private function makeSut(array $config = []): DoclingConverter
    {
        $sut = new DoclingConverter();
        $sut->setConfig(['api_url' => self::API_URL, 'timeout' => 240] + $config);
        return $sut;
    }

    private function fakeSuccess(): void
    {
        Http::fake([
            self::API_URL . '/*' => Http::response([
                'document' => ['md_content' => '# Converted Content'],
            ], 200),
        ]);
    }

    /**
     * Reads a scalar field from a recorded multipart request.
     */
    private function formField(Request $request, string $name): mixed
    {
        foreach ($request->data() as $part) {
            if (($part['name'] ?? null) === $name) {
                return $part['contents'] ?? null;
            }
        }

        return null;
    }

    // =========================================================================
    // isValidConfig
    // =========================================================================

    #[DataProvider('provideTestItIsValidConfigData')]
    public function testItIsValidConfig(array $config, bool $expected): void
    {
        static::assertSame($expected, DoclingConverter::isValidConfig($config));
    }

    public static function provideTestItIsValidConfigData(): iterable
    {
        yield 'valid config' => [['api_url' => 'https://docling.example.com:5001'], true];
        yield 'missing api_url' => [[], false];
        yield 'invalid url' => [['api_url' => 'not-a-url'], false];
        yield 'non-string url' => [['api_url' => 123], false];
    }

    // =========================================================================
    // isAvailable / getAllowedMimeTypes
    // =========================================================================

    public function testItIsAvailable(): void
    {
        static::assertTrue($this->makeSut()->isAvailable());
    }

    public function testItGetAllowedMimeTypesContainsPdfAndOfficeDocuments(): void
    {
        $types = $this->makeSut()->getAllowedMimeTypes();

        static::assertContains('application/pdf', $types);
        static::assertContains('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $types);
        static::assertContains('image/png', $types);
    }

    // =========================================================================
    // convert — request shape
    // =========================================================================

    public function testItConvertPostsToTheConvertFileEndpoint(): void
    {
        $this->fakeSuccess();

        $this->makeSut()->convert(FileReference::fromContent('report.pdf', '%PDF-1.4'));

        Http::assertSent(fn (Request $request) => $request->url() === self::API_URL . '/v1/convert/file');
    }

    public function testItConvertRequestsMarkdownOutput(): void
    {
        $this->fakeSuccess();

        $this->makeSut()->convert(FileReference::fromContent('report.pdf', '%PDF-1.4'));

        Http::assertSent(fn (Request $request) => $this->formField($request, 'to_formats') === 'md');
    }

    public function testItConvertDoesNotSelectAVlmPipelineByDefault(): void
    {
        $this->fakeSuccess();

        $this->makeSut()->convert(FileReference::fromContent('report.pdf', '%PDF-1.4'));

        Http::assertSent(fn (Request $request) => $this->formField($request, 'pipeline') === null
            && $this->formField($request, 'vlm_pipeline_preset') === null);
    }

    public function testItConvertSendsVlmPipelineAndPresetWhenConfigured(): void
    {
        $this->fakeSuccess();

        $this->makeSut(['pipeline' => 'vlm', 'vlm_preset' => 'alias_ocr'])
            ->convert(FileReference::fromContent('report.pdf', '%PDF-1.4'));

        Http::assertSent(fn (Request $request) => $this->formField($request, 'pipeline') === 'vlm'
            && $this->formField($request, 'vlm_pipeline_preset') === 'alias_ocr');
    }

    public function testItConvertFallsBackToTheDefaultPresetWhenNoneIsConfigured(): void
    {
        $this->fakeSuccess();

        $this->makeSut(['pipeline' => 'vlm'])
            ->convert(FileReference::fromContent('report.pdf', '%PDF-1.4'));

        Http::assertSent(fn (Request $request) => $this->formField($request, 'vlm_pipeline_preset') === 'default');
    }

    public function testItConvertSendsTheOriginalFilename(): void
    {
        $this->fakeSuccess();

        $this->makeSut()->convert(FileReference::fromContent('annual report.pdf', '%PDF-1.4'));

        Http::assertSent(fn (Request $request) => $request->hasFile('files', null, 'annual report.pdf'));
    }

    // =========================================================================
    // convert — response handling
    // =========================================================================

    public function testItConvertReturnsMarkdownAsFileReference(): void
    {
        $this->fakeSuccess();

        $result = $this->makeSut()->convert(FileReference::fromContent('report.pdf', '%PDF-1.4'));
        $files = iterator_to_array($result);

        static::assertCount(1, $files);
        static::assertSame('report.md', $files[0]->getOriginalFilename());
        static::assertSame('# Converted Content', $files[0]->getContent());
    }

    public function testItConvertReturnsEmptyCollectionWhenNoMarkdownIsReturned(): void
    {
        Http::fake([
            self::API_URL . '/*' => Http::response(['document' => []], 200),
        ]);

        $result = $this->makeSut()->convert(FileReference::fromContent('report.pdf', '%PDF-1.4'));

        static::assertCount(0, $result);
    }

    public function testItConvertThrowsConversionFailedExceptionOnNonSuccessResponse(): void
    {
        Http::fake([
            self::API_URL . '/*' => Http::response('Unknown preset', 500),
        ]);

        $this->expectException(ConversionFailedException::class);
        $this->expectExceptionMessageMatches('/500/');

        $this->makeSut()->convert(FileReference::fromContent('report.pdf', '%PDF-1.4'));
    }

    public function testItConvertThrowsConversionFailedExceptionWhenDoclingReportsFailureStatus(): void
    {
        Http::fake([
            self::API_URL . '/*' => Http::response([
                'status' => 'failure',
                'document' => ['md_content' => null],
                'errors' => [
                    ['error_message' => 'docling-parse could not load document'],
                ],
            ], 200),
        ]);

        $this->expectException(ConversionFailedException::class);
        $this->expectExceptionMessageMatches('/failure/');
        $this->expectExceptionMessageMatches('/docling-parse could not load document/');

        $this->makeSut()->convert(FileReference::fromContent('corrupt.pdf', '%PDF-1.4'));
    }

    public function testItConvertAcceptsSuccessStatus(): void
    {
        Http::fake([
            self::API_URL . '/*' => Http::response([
                'status' => 'success',
                'document' => ['md_content' => '# Converted Content'],
            ], 200),
        ]);

        $result = $this->makeSut()->convert(FileReference::fromContent('report.pdf', '%PDF-1.4'));

        static::assertCount(1, $result);
    }
}
