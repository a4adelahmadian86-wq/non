import asyncio
import json as jsonlib
import os
import unittest
from unittest.mock import patch

import httpx

import file_pipeline
import provider_broker


class FakeResponse:
    def __init__(self, body, status_code=200, url="https://provider.test"):
        self._body = body
        self.status_code = status_code
        self.headers = {}
        self.request = httpx.Request("POST", url)

    def raise_for_status(self):
        if self.status_code >= 400:
            response = httpx.Response(self.status_code, request=self.request, headers=self.headers)
            raise httpx.HTTPStatusError("mock provider error", request=self.request, response=response)

    def json(self):
        return self._body


class FakeAsyncClient:
    calls = []
    lease_providers = []

    def __init__(self, *args, **kwargs):
        self.options = kwargs

    async def __aenter__(self):
        return self

    async def __aexit__(self, exc_type, exc, tb):
        return False

    async def get(self, url, headers=None, **kwargs):
        self.calls.append({"method": "GET", "url": url, "headers": headers or {}})
        return FakeResponse({"configured": True, "ready_for_text": True}, url=url)

    async def post(self, url, headers=None, json=None, data=None, files=None, **kwargs):
        payload = json or {}
        self.calls.append({
            "method": "POST", "url": url, "headers": headers or {},
            "json": payload, "data": data or {}, "files": files or {},
        })
        if url.endswith("/lease"):
            capability = payload.get("capability", "text")
            provider = self.lease_providers.pop(0) if self.lease_providers else "cloudflare"
            models = {
                "cloudflare": {
                    "text": "@cf/openai/gpt-oss-20b",
                    "vision": "@cf/moondream/moondream3.1-9B-A2B",
                    "audio": "@cf/openai/whisper-large-v3-turbo",
                },
                "groq": {"text": "openai/gpt-oss-20b", "audio": "whisper-large-v3-turbo"},
                "gemini": {"text": "gemini-3.8-flash"},
            }
            lease = {
                "request_id": "00000000-0000-4000-8000-000000000001",
                "provider": provider,
                "api_key": provider + "-leased-test-key",
                "model": models[provider][capability],
                "capability": capability,
            }
            if provider == "cloudflare":
                lease["account_identifier"] = "0123456789abcdef0123456789abcdef"
            return FakeResponse(lease, url=url)
        if url.endswith("/report"):
            return FakeResponse({"recorded": True}, url=url)
        if url.endswith("/ai/v1/chat/completions") or url.endswith("/openai/v1/chat/completions"):
            response = {
                "summary": "خلاصه بررسی",
                "findings": [],
                "facts": [],
                "sample_pages": [],
                "sample_sheets": [],
            }
            return FakeResponse({
                "choices": [{"message": {"content": jsonlib.dumps(response, ensure_ascii=False)}}],
                "usage": {"prompt_tokens": 20, "completion_tokens": 10},
            }, url=url)
        if "/ai/run/" in url and "moondream" in url:
            return FakeResponse({
                "success": True,
                "result": {"answer": "تصویر شامل یک محصول است."},
                "usage": {"prompt_tokens": 2500, "completion_tokens": 120},
            }, url=url)
        if "/ai/run/" in url and "whisper" in url:
            return FakeResponse({"success": True, "result": {"text": "متن صوت فارسی"}}, url=url)
        if url.endswith("/audio/transcriptions"):
            return FakeResponse({"text": "متن صوت فارسی"}, url=url)
        return FakeResponse({"success": True, "result": {"response": "ok"}}, url=url)


class ProviderBrokerIntegrationTests(unittest.TestCase):
    def setUp(self):
        FakeAsyncClient.calls = []
        FakeAsyncClient.lease_providers = []
        self.env = patch.dict(os.environ, {
            "PRODUCT_AI_BROKER_URL": "https://farast.example/api/internal/product-ai",
            "PRODUCT_AI_BROKER_ALLOWED_HOSTS": "farast.example",
            "PRODUCT_AI_BROKER_TOKEN": "broker-test-token",
            "SUPERVISOR_OFFLINE_MODE": "false",
            "CLOUDFLARE_API_TOKEN": "",
            "CLOUDFLARE_ACCOUNT_ID": "",
            "GROQ_API_KEY": "",
            "GEMINI_API_KEY": "",
        }, clear=False)
        self.env.__enter__()
        self.http_patch = patch("provider_broker.httpx.AsyncClient", FakeAsyncClient)
        self.http_patch.start()

    def tearDown(self):
        self.http_patch.stop()
        self.env.__exit__(None, None, None)

    def test_broker_lease_and_usage_report_use_only_the_laravel_service_token(self):
        account = asyncio.run(provider_broker.lease("text", estimated_tokens=5000))
        asyncio.run(provider_broker.report(account, success=True, http_status=200, input_tokens=20, output_tokens=10))
        self.assertEqual(account["provider"], "cloudflare")
        self.assertTrue(all(call["headers"]["Authorization"] == "Bearer broker-test-token" for call in FakeAsyncClient.calls))
        self.assertTrue(any(call["url"].endswith("/lease") for call in FakeAsyncClient.calls))
        self.assertTrue(any(call["url"].endswith("/report") for call in FakeAsyncClient.calls))
        self.assertNotIn("cloudflare-leased-test-key", jsonlib.dumps([call["headers"] for call in FakeAsyncClient.calls]))

    def test_legacy_provider_environment_keys_do_not_enable_direct_routing(self):
        with patch.dict(os.environ, {
            "PRODUCT_AI_BROKER_URL": "",
            "PRODUCT_AI_BROKER_TOKEN": "",
            "CLOUDFLARE_API_TOKEN": "legacy-cloudflare-key",
            "CLOUDFLARE_ACCOUNT_ID": "legacy-account",
            "GROQ_API_KEY": "legacy-groq-key",
            "GEMINI_API_KEY": "legacy-gemini-key",
        }, clear=False):
            self.assertFalse(provider_broker.broker_configured())
            self.assertFalse(file_pipeline.groq_provider_ready())
            result = asyncio.run(file_pipeline.analyze_extracted_content("متن آزمایشی", {"detected_file_type": "text"}))
            self.assertEqual(result["analysis_status"], "not_configured")
        self.assertEqual(FakeAsyncClient.calls, [])

    def test_text_analysis_uses_the_broker_leased_cloudflare_key(self):
        result = asyncio.run(file_pipeline.analyze_extracted_content(
            "این متن برای بررسی دقیق محتوای فایل است.",
            {"detected_file_type": "text"},
        ))
        self.assertEqual(result["analysis_status"], "completed")
        self.assertEqual(result["analysis_provider"], "cloudflare")
        provider_calls = [call for call in FakeAsyncClient.calls if call["url"].endswith("/ai/v1/chat/completions")]
        self.assertEqual(len(provider_calls), 1)
        self.assertEqual(provider_calls[0]["headers"]["Authorization"], "Bearer cloudflare-leased-test-key")
        self.assertEqual(provider_calls[0]["json"]["model"], "@cf/openai/gpt-oss-20b")
        self.assertNotIn("response_format", provider_calls[0]["json"])
        self.assertTrue(any(call["url"].endswith("/report") for call in FakeAsyncClient.calls))

    def test_groq_gpt_oss_uses_documented_json_object_mode(self):
        FakeAsyncClient.lease_providers = ["groq"]
        result = asyncio.run(file_pipeline.analyze_extracted_content(
            "این متن برای بررسی دقیق محتوای فایل است.",
            {"detected_file_type": "text"},
        ))
        self.assertEqual(result["analysis_status"], "completed")
        self.assertEqual(result["analysis_provider"], "groq")
        provider_calls = [call for call in FakeAsyncClient.calls if call["url"].endswith("/openai/v1/chat/completions")]
        self.assertEqual(len(provider_calls), 1)
        self.assertEqual(provider_calls[0]["headers"]["Authorization"], "Bearer groq-leased-test-key")
        self.assertEqual(provider_calls[0]["json"]["response_format"], {"type": "json_object"})

    def test_maximum_extracted_text_fits_groq_free_tpm_and_daily_token_caps(self):
        FakeAsyncClient.lease_providers = ["groq"] * 14
        result = asyncio.run(file_pipeline.analyze_extracted_content(
            "x" * 120_000,
            {"detected_file_type": "text"},
        ))
        lease_calls = [call for call in FakeAsyncClient.calls if call["url"].endswith("/lease")]
        estimates = [call["json"]["estimated_tokens"] for call in lease_calls]
        self.assertEqual(result["analysis_status"], "completed")
        self.assertEqual(result["analysis_batch_count"], 14)
        self.assertEqual(len(lease_calls), 14)
        self.assertLessEqual(max(estimates), 8000)
        self.assertEqual(sum(estimates), 105000)
        self.assertLessEqual(sum(estimates), 180000)

    def test_vision_uses_the_leased_account_and_disables_gateway_payload_logging(self):
        from io import BytesIO
        from PIL import Image

        stream = BytesIO()
        Image.new("RGB", (24, 24), "white").save(stream, format="JPEG")
        result = asyncio.run(file_pipeline.analyze_image_with_cloudflare(
            stream.getvalue(), "image/jpeg", {"title": "تصویر محصول"},
        ))
        self.assertIn("تصویر شامل", result)
        request = next(call for call in FakeAsyncClient.calls if "/ai/run/" in call["url"])
        self.assertEqual(request["headers"]["Authorization"], "Bearer cloudflare-leased-test-key")
        self.assertNotIn("cf-aig-gateway-id", request["headers"])
        self.assertTrue(request["json"]["image"].startswith("data:image/jpeg;base64,"))
        report = next(call for call in FakeAsyncClient.calls if call["url"].endswith("/report"))
        self.assertEqual(report["json"]["input_tokens"], 2500)
        self.assertEqual(report["json"]["output_tokens"], 120)

    def test_unknown_duration_audio_fails_over_to_broker_approved_groq_only(self):
        FakeAsyncClient.lease_providers = ["cloudflare", "groq"]
        with patch("file_pipeline._estimate_cloudflare_audio_neurons", return_value=0):
            text, truncated = asyncio.run(file_pipeline._transcribe_audio_with_single_lease(b"audio-data", "private-name.wav"))
        self.assertEqual(text, "متن صوت فارسی")
        self.assertFalse(truncated)
        self.assertFalse(any("/ai/run/" in call["url"] for call in FakeAsyncClient.calls))
        groq_request = next(call for call in FakeAsyncClient.calls if call["url"].endswith("/audio/transcriptions"))
        self.assertEqual(groq_request["headers"]["Authorization"], "Bearer groq-leased-test-key")
        self.assertEqual(groq_request["files"]["file"][0], "upload.audio")

    def test_groq_chat_endpoint_accepts_only_a_broker_lease(self):
        url, headers, model = provider_broker.chat_endpoint({
            "provider": "groq",
            "api_key": "leased-groq-key",
            "model": "openai/gpt-oss-20b",
        })
        self.assertEqual(url, "https://api.groq.com/openai/v1/chat/completions")
        self.assertEqual(headers["Authorization"], "Bearer leased-groq-key")
        self.assertEqual(model, "openai/gpt-oss-20b")

    def test_public_broker_endpoints_must_use_https_and_the_exact_internal_path(self):
        invalid = [
            "http://farast.example/api/internal/product-ai",
            "https://farast.example/other",
            "https://127.0.0.1/api/internal/product-ai",
            "https://169.254.169.254/api/internal/product-ai",
            "https://unlisted.example/api/internal/product-ai",
            "https://farast.example:444/api/internal/product-ai",
        ]
        for url in invalid:
            with patch.dict(os.environ, {
                "PRODUCT_AI_BROKER_URL": url,
                "PRODUCT_AI_BROKER_TOKEN": "broker-test-token",
            }, clear=False):
                self.assertFalse(provider_broker.broker_configured(), url)

    def test_cloudflare_daily_quota_detection_is_provider_scoped(self):
        response = httpx.Response(
            429,
            json={"errors": [{"message": "Daily Neuron quota exceeded"}]},
            request=httpx.Request("POST", "https://provider.test"),
        )
        self.assertTrue(provider_broker.is_cloudflare_daily_quota_error({"provider": "cloudflare"}, response))
        self.assertFalse(provider_broker.is_cloudflare_daily_quota_error({"provider": "groq"}, response))


if __name__ == "__main__":
    unittest.main()
