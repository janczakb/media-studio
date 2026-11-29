---
title: "OCR for images and scanned PDFs"
description: "Extract source-language text without enabling visual auto-tagging or document thumbnails."
---

OCR is a text-extraction capability, not visual tagging. Native PDF text layers
can be extracted without a paid OCR request. For a textless image/page, the
shipped OCR adapter uses Google Vision. Install the optional search migrations
and configure the provider credential before enabling it.

```bash
php artisan vendor:publish --tag=media-studio-search-migrations
php artisan migrate
```

For a first run, set the server-side `FLEX_MEDIA_STUDIO_VISION_KEY`, enable OCR
for just images or just scanned PDFs, and keep automatic extraction off until
you verify a sample. For scanned PDFs, install Poppler and check the binary
paths on the worker host.

## OCR for images and scanned PDF pages

OCR is independent of visual labels. You can leave `intelligence.enabled` off
while extracting text. Google Cloud Vision is the supported OCR provider; the
Moondream and Rekognition image-label adapters do not become document OCR engines.

```php
// Relevant sections of config/media-studio.php; retain your other settings.
'intelligence' => [
    'providers' => [
        'google_vision' => ['key' => env('FLEX_MEDIA_STUDIO_VISION_KEY')],
    ],
],
'search' => [
    'content' => [
        'enabled' => true,
        'max_source_bytes' => 4194304,
        'large_threshold_bytes' => 1048576,
        'oversize_policy' => 'skip',
        'max_characters' => 12000,
        'pdf' => [
            'enabled' => true,
            'text_binary' => '/usr/bin/pdftotext',
            'info_binary' => '/usr/bin/pdfinfo',
            'max_pages' => 25,
            'timeout_seconds' => 10,
        ],
        'ocr' => [
            'enabled' => true,
            'provider' => 'google_vision',
            'images' => true,
            'scanned_pdf' => true,
            'language_hints' => [],
            'max_pixels' => 16000000,
            'max_pdf_pages' => 5,
            'pdf_binary' => '/usr/bin/pdftoppm',
            'pdf_edge' => 2048,
            'page_timeout_seconds' => 15,
            'max_seconds' => 90,
        ],
    ],
    // Keep enabled, Meilisearch and cache settings here.
],
```

Run [one explicit extraction](#run-one-explicit-extraction) to test this profile.
With the example's `skip` policy, files over 1 MiB are skipped even though
`max_source_bytes` is 4 MiB. Use `bounded` if you intend to admit larger sources
up to that cap. The OCR image sent to the provider has a separate 4 MiB limit.
Leave `language_hints` empty for provider detection or supply up to eight
supported language hints, for example `['pl', 'en']`. Hints guide recognition
without translating the output.

JPEG, PNG, WebP and AVIF are supported;
AVIF is temporarily decoded into a provider-compatible JPEG when needed. Image OCR
reads the managed original under the text-extraction source cap; it does not use
the separate visual-tagging rendition selector. It never uploads a publicly
accessible source URL. Source dimensions, bytes and UTF-8 provider output are
validated. Provider responses request text without per-character geometry, with a
256KiB response ceiling. Only the bounded text projection is retained.

PDF processing first extracts native text. Only textless pages are rasterized for
OCR, one page at a time. Pages with native text do not incur OCR requests. A blank
page can still produce an empty OCR result. The page cap, character budget and
elapsed-time admission budget can leave the document partially indexed. The last
admitted page may finish after the admission deadline, within its own decoder and
HTTP timeouts. No full-document coverage is claimed for limited runs.

Access/current-version checks run before each OCR page request and again before
publication. A completed current-version extraction with the same processing
profile is reused without a second OCR call. Changing queue routing does not
invalidate that result. Changing processing limits does. Private temporary files
are closed and removed after success or failure. Raw OCR payloads, page images and
all-language copies are not stored.


## Run one explicit extraction

```bash
php artisan media-studio:search-extract WORKSPACE_ID ENTRY_ID user USER_ID
```

The registered principal needs workspace access and `studio.files.process` (or your configured equivalent). Use an
actual managed entry ID; this command does not recursively scan the library.
For new uploads, opt into [automatic content admission](/search-content-indexing#automatically-extract-newly-uploaded-content)
and run the `media-content` queue. Existing/imported files are not automatically
backfilled. Failed or ambiguous paid operations are not retried automatically.

## Make extracted text searchable

Enable and configure the optional Meilisearch integration, apply index settings
and synchronize the prepared projections. Extraction alone does not configure
an engine or its semantic embedder. See [content indexing](/search-content-indexing)
and [semantic retrieval](/semantic-search).

## Verify the result in Studio

- For an image with a readable phrase, open its current preview and look for
  the OCR text section. It requires `studio.ai.view` and shows up to 4,000
  characters. The preview can be marked partial because of processing limits
  or because it only shows an excerpt.
- For a scanned PDF, use a textless page with a known phrase. After extraction
  and successful synchronization, search for that phrase using **Inside files**.
  The image inspector's OCR text section is specific to images.
- Repeat with a PDF that already contains selectable text. The native extraction
  path should find the phrase without an OCR request for the page.

## Diagnose results

| Outcome | Meaning / next step |
| --- | --- |
| PDF has readable text already | Native text extraction is used for those pages; OCR is reserved for textless pages. |
| Partial extraction | Page, character or admission-time budget ended; it is not full-document coverage. |
| Empty OCR text | The image/page may contain no recognizable text; do not fabricate a successful transcript. |
| `skipped_size` | Check both the large-file threshold and source cap, then choose `skip` or `bounded` deliberately. |
| No automatic job | Check content.enabled, automatic, MIME/size admission, pending-job cap and async queue. |
| Upload shows only a file icon | OCR is not thumbnail generation; configure [document thumbnails](/document-thumbnails) separately. |
| Old text after replacing a file | Inspect version/profile state and synchronization; stale source fingerprints are rejected rather than trusted. |
