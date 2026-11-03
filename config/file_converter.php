<?php


use App\Services\FileConverter\Handlers\GwdgDoclingConverter;
use App\Services\FileConverter\Handlers\HawkiDocConverter;
use App\Services\FileConverter\Handlers\KreuzbergConverter;
use App\Services\FileConverter\Handlers\DoclingConverter;

return [

    'default' => env('FILE_CONVERTER', 'hawki_converter'),
    'fallback' => 'hawki_converter',

    /*
    |--------------------------------------------------------------------------
    | Pre-processing Binaries
    |--------------------------------------------------------------------------
    | Paths to the external binaries used by ImagePreProcessingConverter.
    | Override these if the executables are not on the system PATH.
    |
    | FILE_CONVERTER_BINARY_RSVG_CONVERT  – rsvg-convert (librsvg2-bin)
    | FILE_CONVERTER_BINARY_IMAGE_MAGICK  – ImageMagick convert / magick
    */
    'binaries' => [
        'rsvg_convert' => env('FILE_CONVERTER_BINARY_RSVG_CONVERT', 'rsvg-convert'),
        'image_magick'  => env('FILE_CONVERTER_BINARY_IMAGE_MAGICK', 'convert'),
    ],
    /*
    | When setting large timeouts make sure the infrastructure supports it and consider increasing
    | server configurations default timeouts like nginx 60s defaults 
    */ 
    'converters' => [
        'hawki_converter' => [
            'api_url' => env('HAWKI_FILE_CONVERTER_API_URL'),
            'api_key' => env('HAWKI_FILE_CONVERTER_API_KEY'),
            'class' => HawkiDocConverter::class,
            'timeout' => env('HAWKI_FILE_CONVERTER_TIMEOUT', 60),
        ],
        'gwdg_docling' =>[
            'api_url' => env('GWDG_FILE_CONVERTER_API_URL', 'https://chat-ai.academiccloud.de/v1/documents/convert'),
            'api_key' => env('GWDG_API_KEY'),
            'class' => GwdgDoclingConverter::class,
            'timeout' => env('GWDG_FILE_CONVERTER_TIMEOUT', 240),
        ],
        'kreuzberg' => [
            'api_url' => env('KREUZBERG_FILE_CONVERTER_API_URL'),
            'class' => KreuzbergConverter::class,
            'timeout' => env('KREUZBERG_FILE_CONVERTER_TIMEOUT', 60),
        ],
        'docling' => [
            'api_url' => env('DOCLING_API_URL', 'http://docling-serve:5001'),
            // Docling Serve defaults to the `standard` pipeline (layout + local OCR).
            // Set to `vlm` to run pages through a VLM preset instead, which is what
            // routes the conversion to a remote (API-based) model.
            'pipeline' => env('DOCLING_PIPELINE', 'standard'),
            // OCR preset registered in docling-serve via DOCLING_SERVE_CUSTOM_OCR_PRESETS.
            // Sent as `ocr_preset` for the `standard` pipeline only.
            'ocr_preset' => env('DOCLING_OCR_PRESET'),
            // Preset id registered in docling-serve via DOCLING_SERVE_CUSTOM_VLM_PRESETS.
            // `default` resolves to DOCLING_SERVE_DEFAULT_VLM_PRESET.
            'vlm_preset' => env('DOCLING_VLM_PRESET'),
            'class' => DoclingConverter::class,
            'timeout' => env('DOCLING_FILE_CONVERTER_TIMEOUT', 240),
        ],
    ]
];
