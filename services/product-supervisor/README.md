# FARAST Product Supervisor

An isolated, stateless product-quality review service. It is separate from the existing voice/AI gateway and never publishes a product.

## Provider routing and account pools

All Product Supervisor provider credentials are managed in Laravel, not in this worker's environment. The admin page is `/admin/ai-providers`. It supports an unbounded number of account/key records with pagination, encrypted secrets, model/capability selection, explicit privacy and free-tier acknowledgements, per-account tests, enable/disable, and retirement.

The canonical management page is `/admin/ai-providers`; the former `/admin/product-ai-providers` URL redirects there. The Windows setup helper does not treat a reachable broker as proof that an AI model is ready: it enables semantic AI only when both file-text and vision capacity are verified. If either is missing, it starts in explicit structural/offline mode and prints the missing capability; audio readiness is reported separately. Add and test the provider accounts in the central admin page, then rerun the helper to activate the capabilities.

The worker obtains a short-lived account lease from Laravel for each model request. The broker:
- chooses only a recently verified, enabled account whose provider terms, free-tier and privacy confirmations are present;
- enforces separate raw-image/audio approval and requires account-level ZDR for Groq;
- groups keys that share one provider billing account so their quota is counted once; soft-deleted accounts and their usage history continue to reserve that provider group, and a group cannot be changed after its first recorded usage;
- reserves requests/tokens atomically before sending data, distributes work across keys in the same billing group, and tracks actual token usage where the provider reports it;
- reads supported rate-limit response headers, cools down a depleted billing group, and tries another eligible provider/group rather than rotating keys to evade a quota;
- disables credentials after authentication failures and preserves non-secret usage history when a key is retired.

Supported capabilities are deliberately constrained: Cloudflare supports text, image and audio; Groq supports text and audio only and requires confirmed ZDR. Although Groq Qwen 3.8 27B accepts images, Groq currently lists it as a Preview model, so FARAST intentionally excludes it from production image routing; Gemini Free is disabled by default in every environment. An explicit `PRODUCT_AI_GEMINI_FREE_LOCAL_TESTING=true` opt-in is required even for private local tests, and must only be considered after reviewing Google's age and regional restrictions. Google requires Paid Services with an active Cloud Billing account when an API client is made available to users in the EEA, Switzerland or the UK. A default model is selected automatically for each enabled capability, and the admin can override text, vision and audio models independently. More providers can be added through the same broker contract without creating another queue or credential store.

### Canonical provider status contract

The worker's `provider_status` uses these capability-level keys as the authoritative result of broker-routed inference:

- `provider_broker_text`: semantic text analysis completed.
- `provider_broker_vision`: image/visual analysis completed.
- `provider_broker_transcription`: audio transcription completed.

Provider-specific keys such as `cloudflare_text`, `groq_text` and their modality variants are retained for diagnostics and compatibility; they are not a substitute for the canonical broker status. Laravel consumers must prefer the canonical key and accept a modality as complete only when its status is exactly `completed`. A reachable API, enabled account, generic provider status, or partial response is not proof of a completed modality.

Completion gates are intentionally strict: text requires all expected analysis batches to succeed; vision requires a completed vision result plus a complete visual inventory and no visual truncation; audio requires a completed transcription result, a known `transcription_truncated` field, and that field to be false. Intake, document processing, product-knowledge context, metadata approval and private knowledge-bundle publication must apply the same rules. Missing, partial, unavailable or offline-disabled modality results fail closed and must never be treated as approved knowledge.


Optional quota values entered in the panel are conservative operator-configured caps. Provider-reported rate-limit headers and actual usage are recorded automatically when available, but not every provider exposes its full daily/monthly free allocation through an API. When an allocation is not exposed, the broker observes provider throttling and pauses the billing group on 429; it never falls back to a paid provider. A green connection test is not proof of unlimited free usage. The operator must verify the account's current free plan, terms, retention controls and any shared billing/project quota. Multiple API keys may be used within the same billing organization for key-level redundancy, but separate free accounts must not be rotated or pooled to multiply a provider's free quota. The current broker enforces one quota group per provider; all keys for that provider must share the same billing organization/project. A 429 pauses every key in that group.

Cloudflare Workers Free has a hard daily allocation of 10,000 Neurons per Cloudflare account, resetting at 00:00 UTC. This allocation is shared with every other Workers AI workload on that account; the broker can count only FARAST requests, so use a dedicated Workers Free account with no paid billing and no other AI workloads. The broker reserves model-specific Neuron estimates for GPT-OSS and Moondream, estimates Whisper usage for WAV files, calculates Neuron usage from provider-reported token counts when available, and enforces the shared 10,000-Neuron cap before new leases. If an audio container's duration cannot be estimated safely, the Cloudflare audio lease is rejected before inference and the broker may try an eligible Groq account with confirmed ZDR; no unmetered Cloudflare audio request is sent. Cloudflare model overrides are restricted to the supported free-cost models so the budget estimator remains known.

Privacy terms checked against the providers' current documentation on 2026-12-12:
- Cloudflare Workers AI states that standard inference is zero-retention after request processing and Customer Content is not used to train models. Do not enable stateful features, storage integrations, AI Gateway logging, payload collection or caching for this pipeline; legal/security exceptions still apply.
- Groq does not retain ordinary inference inputs/outputs by default, but may temporarily retain them for reliability or abuse investigations for up to 30 days. The account must have ZDR enabled to be eligible in FARAST; usage metadata remains collected.
- Gemini Free is disabled by default; even private local testing requires the explicit `PRODUCT_AI_GEMINI_FREE_LOCAL_TESTING=true` opt-in. It must not be used if the API client is likely to be accessed by under-18s. Google requires Paid Services with active Cloud Billing when an API client is made available to users in the EEA, Switzerland or the UK. Where Free use is permitted, unpaid content may still be used to improve Google's products, so Gemini remains limited to redacted metadata and compact reports—not original files, raw chunks, image bytes or audio.
- These provider controls do not replace the operator's legal basis, notices, minimization duties or review of current terms. Do not send sensitive or regulated data to an external provider merely because a privacy checkbox is available.

Official provider references (recheck before adding an account because free tiers and retention terms can change):
- Cloudflare Workers AI pricing and model Neuron costs: https://developers.cloudflare.com/workers-ai/platform/pricing/
- Groq rate limits and response headers: https://console.groq.com/docs/rate-limits
- Groq data controls and ZDR: https://console.groq.com/docs/your-data
- Gemini API pricing and free-tier terms: https://ai.google.dev/gemini-api/docs/pricing
- Gemini API data use and privacy: https://ai.google.dev/gemini-api/docs/data-privacy

No provider key is stored in the supervisor environment. The worker needs `PRODUCT_AI_BROKER_URL` (the Laravel base URL ending in `/api/internal/product-ai`), `PRODUCT_AI_BROKER_TOKEN`, and `PRODUCT_AI_BROKER_ALLOWED_HOSTS`. For a public HTTPS URL, the latter must contain the exact hostname (or comma-separated exact hostnames); wildcards, suffix matches and non-standard HTTPS ports are rejected before the shared broker token is sent. The token must match Laravel's `PRODUCT_AI_BROKER_TOKEN`. Both values are secrets; the broker returns only one leased key over authenticated HTTPS for the duration of a request. `SUPERVISOR_OFFLINE_MODE=true` is the hard kill switch. The domestic fallback remains offline and has no provider credentials.

## File safety and privacy

- Uploads are handled as request-scoped temporary data and are not persisted by this service. The ASGI upload spool and the optional ClamAV temporary file are closed/removed after processing.
- Maximum upload size is 25 MiB. Request bodies are bounded. File type is determined from content signatures, not just the supplied extension or MIME type.
- Executables and scripts are rejected. ZIP archives have entry-count, expanded-size, compression-ratio, encryption and path-traversal checks. DOCX, XLSX and PPTX are parsed only after archive checks; spreadsheet and slide extraction are capped. PDF page count and extracted text are bounded. Images are decoded, dimension-checked and resized before provider submission.
- Common private keys, bearer tokens, API keys, email addresses and phone-like values are redacted from extracted text before model submission. Redaction is best-effort and is not a guarantee that all personal or confidential information is removed.
- The raw uploaded file is sent only to the explicitly configured Product Supervisor endpoint for transient inspection. Model calls require a short-lived lease from Laravel's encrypted account pool. Extracted text and metadata are redacted on a best-effort basis; image pixels and audio bytes are not content-redacted and each requires separate per-account privacy approval. If no eligible account has capacity, the endpoint returns a retryable failure and Laravel retains the job for later retry.
- The Product Supervisor endpoint's privacy/local-only policy is independent of every voice-assistant setting. Private local endpoints may use HTTP only on a trusted private network; public endpoints must use HTTPS.
- Laravel invokes this endpoint only after its primary upload scanner has marked the asset clean. If the optional secondary ClamAV scanner in this service is unavailable, the response says `upstream_scan_verified` and separately reports `antivirus_status: not_configured`; it does not pretend a second scan ran. An infected result from the secondary scanner is rejected.
- A successful AI review is advisory only. The endpoint always returns `publication_authorized: false` and `automated_publication: false`.
- Cloudflare Workers AI is the preferred provider only after the explicit external-AI and Workers Free confirmations. Gemini Free is disabled by default and requires an explicit private-local-testing opt-in; production use for EEA/Switzerland/UK users requires Paid Services, which this free-only pool does not configure. Do not use Gemini API as part of a service likely to be accessed by under-18s. Groq file processing requires separate free-tier and account-level ZDR confirmations. These flags are operator assertions, not provider-verified proofs. Never assume a free tier is confidential.
- The Product Supervisor calls the Workers AI account API directly and does not route requests through AI Gateway; no gateway ID or AI Gateway logging headers are sent. Do not add an AI Gateway route or Logpush export to this pipeline without a separate privacy review.
- Gladia remains disabled because its free tier/data-retention terms are not appropriate as a default path for sensitive product uploads.

## Deployment model

The service is stateless. Uploaded files are inspected in request-scoped temporary storage and removed after processing; no product files or customer data are kept on the container filesystem. The Laravel queue remains the durable source of truth and retries when this worker is unavailable. Laravel defaults `FARAST_PRODUCT_SUPERVISOR_LOCAL_ONLY=true`, which blocks public supervisor endpoints. Set it to `false` only after explicitly accepting that the selected external host will transiently receive the original uploaded file for inspection; the endpoint is not a private/local deployment merely because model-provider calls are disabled.

### Deployment endpoint selection (intentionally not selected)

This infrastructure change does not select or deploy an external host. Keep `FARAST_PRODUCT_SUPERVISOR_LOCAL_ONLY=true` until the operator explicitly chooses a private/local endpoint or approves a no-card external host. No provider API key belongs in the supervisor host's environment; only the Laravel broker URL and shared server-to-server token are needed after a host is selected.

The repository's existing `render.yaml` remains an optional deployment reference with automatic deployment disabled; it is not a decision to use Render. The host must be stateless, avoid persistent storage of uploaded files, support HTTPS for public connections, and permit secrets to be configured outside Git. If the chosen host is public, Laravel must remain in local-only mode until the operator knowingly accepts transient transfer of original uploaded files to that host.

When a host is eventually chosen, configure only:
- `SUPERVISOR_API_TOKEN`: shared with Laravel's Product Supervisor endpoint token.
- `PRODUCT_AI_BROKER_URL`: HTTPS URL ending in `/api/internal/product-ai` on the deployed FARAST Laravel site.
- `PRODUCT_AI_BROKER_TOKEN`: the same long random secret as Laravel's `PRODUCT_AI_BROKER_TOKEN`.

Provider keys, model identifiers, free-tier/privacy confirmations and quota caps stay in Laravel at `/admin/ai-providers`; never add them to the host environment or Git. After the host is selected and configured, verify `/health` and authenticated `/v1/ready`, test each account in the admin panel, then run a test product and a test file before enabling production traffic.

### Queue recovery after offline processing

When the domestic Runflare node returns `processing_mode=offline_structural_only`, Laravel saves the extracted content and marks the document as `extracted` or `partial`, not semantically complete. The existing queue is not allowed to call this a successful AI review.

The scheduled `farast:retry-offline-product-documents` command checks only due offline documents. It probes the primary endpoint's authenticated `/v1/ready` and re-dispatches the existing `ProcessProductDocument` job only when a provider-assisted primary is ready. If the primary is still unavailable or the free quota is exhausted, the document remains recoverable and receives another six-hour retry delay. No second queue or second document pipeline is created.

## Domestic Runflare fallback

The same Docker image can run as a temporary domestic fallback node. It is not a VPN, proxy, tunnel, or data store. Runflare's free tier is limited to three months, has no backup, and is explicitly unsuitable for production-critical data. Runflare's terms prohibit VPN/proxy/tunneling workloads.

For the Runflare instance, set only:
- `SUPERVISOR_API_TOKEN`: a new, dedicated random token, different from the primary node.
- `SUPERVISOR_OFFLINE_MODE=true`.

Do not configure Cloudflare, Gemini or Groq credentials on this node. Offline mode deliberately skips all external model calls:
- file reviews perform bounded local file inspection and text extraction, return content chunks and warnings, and never authorize publication;
- product metadata reviews return `needs_changes` with an explicit manual-review warning, never an AI approval;
- after international connectivity returns, Laravel's existing queue can retry the full review through the primary endpoint.

The Laravel `ProductSupervisorClient` now fails over to the next configured endpoint on connection errors, HTTP 408/425/429 and 5xx responses. The primary service maps upstream provider 401/403 access restrictions to 503 so the client can try the next endpoint. It does not fail over on ordinary validation errors such as 400/413/422.

### Runflare setup and renewal

1. Create a free project in the Iran cluster and one Docker service using the existing `services/product-supervisor/Dockerfile`.
2. Connect the existing public GitHub repository through Runflare's GitHub OAuth app; select branch `main`, directory/build context `services/product-supervisor`, and enable auto-pull.
3. Set the two environment variables above in Runflare's service settings. Do not attach a database or persistent volume.
4. Verify public `/health` reports `offline_mode: true` and authenticated `/v1/ready` reports `processing_mode: offline_structural_only`.
5. Set the new URL and its separate token as Laravel's Product Supervisor fallback endpoint only after the health/readiness test.

When the free service expires and is deleted, run `runflare-recreate.cmd` from Windows CMD. It opens the Runflare portal, creates a private local `runflare.env` from the example if needed, copies its contents to the clipboard without printing the token, and then invokes `runflare deploy`. In the portal, create a new Docker item, paste the copied values into Environment Variables → Bulk Edit, save, and return to the CMD window.
 
Keep `runflare.env` private; it is ignored by Git. Its `SUPERVISOR_API_TOKEN` must match Laravel's `FARAST_PRODUCT_SUPERVISOR_FALLBACK_TOKEN`. For an already-existing Docker item, use the simpler `runflare-deploy.cmd`.
 
Runflare's documented CLI deploy command targets an existing project and Docker item; it does not create the new item automatically. The portal creation step cannot be removed without an officially supported project-creation API. No data recovery is needed from Runflare because it stores no source-of-truth data.

Official Runflare documentation:
- https://runflare.com/free-cloud-hosting/
- https://docs.runflare.com/docker/docker-create-app/
- https://docs.runflare.com/docker/deploy-github/
- https://docs.runflare.com/docker/deploy-cli/

## Provider secrets

The service never needs a frontend key. Provider API keys are encrypted in Laravel's AI account pool and are entered only through `/admin/ai-providers`; they are never placed in the supervisor environment. For local Windows operation, the dedicated supervisor token and broker token are written only to Laravel's `.env` and `%LOCALAPPDATA%\\FARAST\\product-supervisor.env`, outside Git. Never commit secrets, place them in frontend code, or send them through chat.

## API

- `GET /health`: public liveness/configuration status; does not disclose secrets.
- `POST /v1/reviews/products`: authenticated product metadata review.
- `POST /v1/reviews/files`: authenticated multipart file inspection. Fields: `file`, `product_id`, `product_title`, `product_type` (`digital_file` or `course`), `primary_scan_status=clean` (asserted by the authenticated Laravel caller after its upload scanner succeeds), optional `category_name`, `tags_json`, and `description`.

Both review endpoints require `Authorization: Bearer <SUPERVISOR_API_TOKEN>`. File review returns detected type, extraction counts, provider status, warnings, antivirus status, and structured findings. It never authorizes publication.

## Local Windows setup

For the current local FARAST development environment, run `setup-product-supervisor.cmd` from the repository root after starting the existing XAMPP MySQL/Apache services. The helper:

- ensures Python 3.12 is available (uses the installed launcher, attempts a user-scope install through Windows Package Manager when available, and otherwise opens the official Python downloads page), then creates an isolated Python 3.12 service virtual environment using the pinned requirements;
- checks the Laravel APP_KEY and local APP_URL, verifies the authenticated internal Product AI status route is reachable, then configures the private local endpoint at 127.0.0.1:8091;
- generates/reuses two independent random server-to-server secrets, writes them only to the local Laravel .env and the Windows user profile (outside Git), clears Laravel's config and route caches and runs the AI permission-sync, storage-usage-ledger, conservative Arvan capacity, Product AI provider-pool, provider tokens-per-minute, and free-provider quota-ceiling migrations;
- creates the independent 32-byte knowledge-encryption key in `.env` if it is missing, without displaying it or replacing an existing valid key; securely back up `.env` outside Git, especially `APP_KEY` and `FARAST_KNOWLEDGE_ENCRYPTION_KEY`—losing either makes previously encrypted provider credentials or knowledge bundles unreadable, and rotating them without a planned re-encryption migration is unsafe;
- verifies Arvan's read-only bucket inventory and the 4.5 GB no-overage safety ceiling, then performs a tiny encrypted write/read/decrypt/checksum/delete test against the exact private bucket `farast-knowledge-ir` on `iran_primary`;
- starts the supervisor bound to 127.0.0.1 only, verifies its health plus authenticated `/v1/ready` and the live Laravel broker connection, then starts/restarts the Laravel document queue worker when `QUEUE_CONNECTION=database` (no separate worker is needed for `sync`); every 30 minutes it runs only `farast:retry-offline-product-documents` so files waiting for a free quota can resume, without starting Laravel's unrelated scheduled tasks; keep this console window open while using the local site.

The helper never asks for, reads, prints, or stores Cloudflare/Groq/Gemini provider keys. Those are entered only in the Laravel admin panel at `/admin/ai-providers`. Save each provider account first (new records remain disabled), use its **Test connection** action, and enable it only after the test succeeds. A failed test must not be bypassed by manually assuming the key is valid. For extra keys, reuse the same real provider account/organization quota group; separate accounts must not be used to multiply free quotas. The service remains local-only and no public hosting provider is selected by this setup.

If the helper reports that APP_URL is not a loopback address, do not force it: the public deployment requires a separate reviewed HTTPS configuration and exact broker hostname allowlist.

## Provider account creation

- **Cloudflare Workers AI (preferred first account):** open [Workers AI REST API setup](https://developers.cloudflare.com/workers-ai/get-started/rest-api/), then in Cloudflare Dashboard → Workers AI → Use REST API → Create a Workers AI API Token. Copy both the token and Account ID; the admin form needs both. If creating a token manually, grant only Workers AI - Read and Workers AI - Edit. Keep the account on Workers Free, not Workers Paid: the free allocation is 10,000 Neurons/day, and the Free plan stops requests after that limit rather than charging for overage. See [current pricing](https://developers.cloudflare.com/workers-ai/platform/pricing/).
- **Groq (optional text/audio fallback):** create a key at [Groq API Keys](https://console.groq.com/keys), then enable Zero Data Retention in [Organization → Settings → Data Controls](https://console.groq.com/settings/data-controls) before adding it. All customers can enable ZDR. The Free Plan's GPT-OSS-20B limits are organization-wide (30 RPM, 1,000 RPD, 8,000 TPM, 200,000 TPD); FARAST applies stricter caps of 25 RPM for text-only accounts or 20 RPM when Whisper audio is enabled, 8,000 TPM, 900 RPD and 180,000 TPD, with TPM reservations enforced across the organization. File analysis uses 9,000-character batches, a 2,500-token output cap and a 7,500-token reservation (at most 14 batches for the 120K extraction limit). Extra keys in the same organization do not multiply quotas. See [rate limits](https://console.groq.com/docs/rate-limits) and [data retention](https://console.groq.com/docs/your-data).
- **Gemini Free:** disabled by default in every environment. Private local testing requires the explicit `PRODUCT_AI_GEMINI_FREE_LOCAL_TESTING=true` opt-in and a prior policy review. Do not use Gemini API as part of a service likely to be accessed by under-18s. If the API client is made available to users in the EEA, Switzerland or the UK, Google requires Paid Services with active Cloud Billing; this free-only broker does not configure Paid Services. Where Free use is permitted, submitted content may be used to improve Google products and reviewed by humans; no sensitive, confidential, personal, file or file-derived content is sent. See [Gemini API terms](https://ai.google.dev/gemini-api/terms) and [Gemini pricing/data use](https://ai.google.dev/gemini-api/docs/pricing).

## Local run

The Docker image and local development use Python 3.12; `.python-version` pins the local interpreter for prebuilt Pydantic Core wheels.

```bash
python -m venv .venv
. .venv/bin/activate
pip install -r requirements.txt
export SUPERVISOR_API_TOKEN='local-only-secret'
export SUPERVISOR_OFFLINE_MODE=false
export PRODUCT_AI_BROKER_URL='https://your-farast-domain/api/internal/product-ai'
export PRODUCT_AI_BROKER_TOKEN='same-long-random-secret-as-laravel'
# Provider API keys are entered only in the FARAST admin account-pool page.
uvicorn main:app --reload --port 8091
```

Run unit tests with `pytest -q`.


## Durable product AI knowledge storage

The supervisor may use extracted chunks, facts, pages and review reports in SQL only as temporary staging while a file is being reviewed. Once an approved knowledge bundle has been written, read back, checksum-verified and marked active on the private Arvan `iran_primary` volume, the publisher removes those content rows and the summary/findings/warnings/media reports from SQL. If Arvan is temporarily unavailable, the encrypted bundle and SQL staging remain only for transfer recovery; after the remote transfer succeeds, `StorageTransferService` dispatches the publisher again to verify the remote bundle and perform the same SQL cleanup. MySQL retains document and processing metadata plus the encrypted-bundle pointer. AI consumer contexts fail closed if the approved Arvan bundle is missing or invalid; they never fall back to SQL staging. Historical bundles may be loaded for supervisor re-review or the authenticated purchased-document reader, but not as unapproved AI context.


The Arvan knowledge volume has a 4.5 GB default capacity ceiling to stay below the 5 GB free allocation with headroom. It is intentionally not raised automatically. Only after upgrading the Arvan plan and checking the account's actual quota should `FARAST_ARVAN_KNOWLEDGE_CAPACITY_BYTES` and the volume capacity be increased together.