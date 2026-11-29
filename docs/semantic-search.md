---
title: "Semantic and hybrid search"
description: "Configure meaning-based retrieval and the embeddings lifecycle."
---

Use this guide to enable optional meaning-based search in the Studio search modal. Keep [Meilisearch setup](/search) and [text extraction](/search-content-indexing) available when comparing results.

## Semantic and hybrid search

Studio uses Meilisearch's native embedding and vector retrieval. PHP does not scan
vectors or contact the image-label provider while searching. Configure the
embedding model separately from the image-analysis provider:

```php
'search' => [
    'enabled' => true,
    'semantic' => [
        'enabled' => true,
        'revision' => 'multilingual-v1',
        'embedder' => [
            'source' => 'huggingFace',
            'model' => 'intfloat/multilingual-e5-small',
            'documentTemplate' => '{{doc.name}} {{doc.ai}} {{doc.content}}',
            'documentTemplateMaxBytes' => 6000,
        ],
    ],
    // Keep your server-only Meilisearch connection here.
],
```

The example identifies a model, not a guarantee of your installation's supported
languages or relevance. Confirm the model/runtime support in your Meilisearch
installation. Studio accepts `huggingFace`, `openAi` and `rest` embedder settings;
credentials, REST templates and provider-specific parameters stay server-side.
The embedding input is capped at 12,000 bytes, with a default 6,000-byte document
template budget. Use an explicit model/revision and validate your languages.
[Meilisearch embedding documentation](https://www.meilisearch.com/docs/capabilities/hybrid_search/getting_started).

## Configure and verify the index

1. Configure the Meilisearch host, server-side key and index name in
   [Meilisearch setup](/search). Apply the search migrations if you use
   scheduled synchronization or content extraction.
2. Run `php artisan media-studio:search-index --configure --limit=120`.
   The command submits a settings task and, when entries exist, a document
   task for the first batch. Inspect both task IDs in Meilisearch. Wait for
   `succeeded` before checking results. On `failed`, inspect the engine's error
   before resubmitting.
3. Continue with the command's printed `Next after` cursor, or use the
   [scheduled synchronization workflow](/search#resumable-synchronization).
4. In Studio, select **By meaning** and search for a paraphrase of a known
   indexed file, such as “boat rental agreement” for a file whose extracted text
   says “charter contract”. Check the result against **Names & tags** and test
   with a user who has no access to that workspace.

For a hosted embedder, the `openAi` source can be configured as follows.
Keep the credential in the Laravel environment and never include it in the
browser SDK configuration.

```php
'embedder' => [
    'source' => 'openAi',
    'model' => 'text-embedding-3-small',
    'apiKey' => env('STUDIO_EMBEDDING_API_KEY'),
],
```

The `rest` source delegates to a compatible embeddings HTTP service. Configure
its URL, dimensions, and request/response mappings according to the
[Meilisearch REST embedder contract](https://www.meilisearch.com/docs/capabilities/hybrid_search/how_to/configure_rest_embedder).
Use the same embedding model and vector dimensions for indexed text and queries.

The default template embeds the file name, available current-version AI
description and non-rejected labels, and available extracted content.
Image analysis and OCR are optional independent sources of text. A photo without
AI metadata or extracted text can still match by its name. This recipe does not
embed the image pixels. When using a remote embedding provider, the rendered
document text and semantic query can be sent to that provider by Meilisearch.

For a model or template change, update the embedder settings and verify successful
re-embedding in Meilisearch. The Studio `revision` setting invalidates old search
cursors. Updating it alone does not rebuild vectors. OCR retains its source-language
text. Cross-language relevance depends on the embedding model and your corpus.

Turning off `search.semantic.enabled` disables semantic queries in Studio.
If the index already has the `studio` embedder, that switch leaves its engine
configuration in place. To stop future embedding work for that index, remove
the embedder in Meilisearch or switch to a separately configured lexical index,
then verify the engine settings before resuming synchronization.

## Pick a search mode in Studio

| Spotlight choice | Behavior |
| --- | --- |
| **Names & tags** | Default. Looks up names and tags in Studio's database. |
| **Inside files** | Searches indexed keywords in names and available indexed text or AI metadata. Requires Meilisearch. |
| **By meaning** | Uses semantic retrieval as you type. Requires the configured embedder. |
| **Smart** | Starts with Names & tags. For a query of at least three characters that does not start with `#`, it expands only after a successful lookup with no matches and no next page. Expansion uses hybrid search when semantic search is enabled, and indexed keyword search otherwise. |

The selected workspace and filters apply to Spotlight results. If **By meaning**
is missing, check both `search.enabled` and `search.semantic.enabled`. If the
mode appears but returns an availability error, check the engine connection and
settings/index tasks. The UI capability flag reflects configuration; it does
not confirm that embedding generation has completed.

## API and result validation

```http
GET /media-studio/api/v1/workspaces/{workspace}/search?q=white%20cat&mode=lexical
GET /media-studio/api/v1/workspaces/{workspace}/search?q=white%20cat&mode=hybrid
GET /media-studio/api/v1/workspaces/{workspace}/search?q=white%20cat&mode=semantic
```

The `/search` endpoint defaults to `lexical`; `hybrid` passes
`semanticRatio: 0.5` and `semantic` passes `semanticRatio: 1.0` to the
engine. The Studio Spotlight endpoint is `/library-search`. It accepts
`exact`, `index`, `hybrid` and `semantic` together with library filters.
Both endpoints require authentication and workspace access. Disabled modes
return 404. An unavailable engine returns 503.

Indexed results use an opaque `nextCursor`. It expires after 15 minutes and
binds the actor, workspace, query, mode, index and semantic configuration.
Spotlight also binds the requested filters. The engine returns up to 60
candidates per request, with a bounded 1000-candidate search window.
After authorization and freshness checks a page can have fewer results even
when it has a next cursor. Ranking may change while the index updates.

The index receives file names, bounded content, and the latest current-version AI
description/non-rejected labels. Results recheck their content and AI projection
fingerprints in SQL. Changing/removing a projection therefore blocks stale hits
before the next engine synchronization. Search is not a permission database.
Real-engine relevance, provider quality/cost and production-scale throughput need
testing against your deployment and corpus; automated transport tests alone do
not establish those results.
