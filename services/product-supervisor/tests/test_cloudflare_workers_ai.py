import asyncio
import base64
import json
import os
import unittest
from io import BytesIO
from unittest.mock import patch

import httpx
from PIL import Image

import cloudflare_provider
import file_pipeline


class FakeResponse:
    def __init__(self, body, status_code=200, url="https://api.cloudflare.test"):
        self._body = body
        self.status_code = status_code
        self.request = httpx.Request("POST", url)
        self._response = httpx.Response(status_code, request=self.request)

    def raise_for_status(self):
        if self.status_code >= 400:
            raise httpx.HTTPStatusError(
                "mock provider error",
                request=self.request,
                response=self._response,
            )

    def json(self):
        return self._body


class FakeAsyncClient:
    calls = []
    response_factory = None

    def __init__(self, *args, **kwargs):
        self.options = kwargs

    async def __aenter__(self):
        return self

    async def __aexit__(self, exc_type, exc, tb):
        return False

    async def post(self, url, headers=None, json=None, **kwargs):
        self.calls.append({"url": url, "headers": headers or {}, "json": json or {}})
        if url.endswith("/lease"):
            capability = (json or {}).get("capability", "text")
            model = {
                "text": "@cf/openai/gpt-oss-20b",
                "vision": "@cf/moondream/moondream3.1-9B-A2B",
                "audio": "@cf/openai/whisper-large-v3-turbo",
            }.get(capability, "@cf/openai/gpt-oss-20b")
            return FakeResponse({
                "request_id": "00000000-0000-4000-8000-000000000001",
                "provider": "cloudflare",
                "account_identifier": "account-test",
                "api_key": "token-test-only",
                "model": model,
                "capability": capability,
            }, url=url)
        if url.endswith("/report"):
            return FakeResponse({"recorded": True}, url=url)
        if type(self).response_factory:
            return type(self).response_factory(url, headers or {}, json or {})
        if url.endswith("/ai/v1/chat/completions"):
            body = {
                "choices": [{
                    "message": {
                        "content": jsonlib_dumps({
                            "summary": "خلاصه",
                            "findings": [],
                            "facts": [],
                            "sample_pages": [],
                            "sample_sheets": [],
                        })
                    }
                }]
            }
            return FakeResponse(body, url=url)
        if "moondream" in url:
            return FakeResponse({"result": {"answer": "تصویر شامل یک محصول است."}}, url=url)
        if "whisper" in url:
            return FakeResponse({"result": {"text": "متن صوت فارسی"}}, url=url)
        return FakeResponse({"result": {"response": "ok"}}, url=url)


def jsonlib_dumps(value):
    return json.dumps(value, ensure_ascii=False)


class CloudflareWorkersAiTests(unittest.TestCase):
    def setUp(self):
        FakeAsyncClient.calls = []
        FakeAsyncClient.response_factory = None
        self.env = patch.dict(os.environ, {
            "SUPERVISOR_EXTERNAL_AI_ENABLED": "true",
            "PRODUCT_AI_BROKER_URL": "https://farast.example/api/internal/product-ai",
            "PRODUCT_AI_BROKER_TOKEN": "broker-test-token",
            "SUPERVISOR_OFFLINE_MODE": "false",
            "CLOUDFLARE_FREE_PLAN_CONFIRMED": "true",
            "CLOUDFLARE_VISION_PRIVACY_CONFIRMED": "true",
            "CLOUDFLARE_AUDIO_PRIVACY_CONFIRMED": "true",
            "GROQ_AUDIO_PRIVACY_CONFIRMED": "true",
            "GROQ_FREE_PLAN_CONFIRMED": "true",
            "CLOUDFLARE_ACCOUNT_ID": "account-test",
            "CLOUDFLARE_API_TOKEN": "token-test-only",
            "CLOUDFLARE_TEXT_MODEL": "@cf/openai/gpt-oss-20b",
            "CLOUDFLARE_VISION_MODEL": "@cf/moondream/moondream3.1-9B-A2B",
            "CLOUDFLARE_AUDIO_MODEL": "@cf/openai/whisper-large-v3-turbo",
            "GROQ_API_KEY": "",
            "GROQ_ZDR_CONFIRMED": "",
        }, clear=False)
        self.env.__enter__()
        self.client_patch = patch("cloudflare_provider.httpx.AsyncClient", FakeAsyncClient)
        self.client_patch.start()

    def tearDown(self):
        self.client_patch.stop()
        self.env.__exit__(None, None, None)

    def test_cloudflare_provider_requires_account_and_scoped_token(self):
        self.assertTrue(cloudflare_provider.cloudflare_provider_ready("text"))
        with patch.dict(os.environ, {"CLOUDFLARE_API_TOKEN": ""}, clear=False):
            self.assertFalse(cloudflare_provider.cloudflare_provider_ready("text"))

    def test_cloudflare_fails_closed_without_explicit_external_and_free_plan_opt_in(self):
        with patch.dict(os.environ, {"SUPERVISOR_EXTERNAL_AI_ENABLED": "false"}, clear=False):
            self.assertFalse(cloudflare_provider.cloudflare_provider_ready("text"))
        with patch.dict(os.environ, {"CLOUDFLARE_FREE_PLAN_CONFIRMED": "false"}, clear=False):
            self.assertFalse(cloudflare_provider.cloudflare_provider_ready("text"))

    def test_offline_kill_switch_blocks_all_external_providers(self):
        with patch.dict(os.environ, {
            "SUPERVISOR_OFFLINE_MODE": "true",
            "GROQ_API_KEY": "test-groq-key",
            "GROQ_ZDR_CONFIRMED": "true",
            "GROQ_FREE_PLAN_CONFIRMED": "true",
            "GROQ_AUDIO_PRIVACY_CONFIRMED": "true",
        }, clear=False):
            self.assertFalse(cloudflare_provider.cloudflare_provider_ready("text"))
            self.assertFalse(file_pipeline.groq_provider_ready())

    def test_groq_requires_both_free_plan_and_zdr_confirmations(self):
        with patch.dict(os.environ, {
            "GROQ_API_KEY": "test-groq-key",
            "GROQ_ZDR_CONFIRMED": "true",
            "GROQ_FREE_PLAN_CONFIRMED": "false",
        }, clear=False):
            self.assertFalse(file_pipeline.groq_provider_ready())
        with patch.dict(os.environ, {
            "GROQ_API_KEY": "test-groq-key",
            "GROQ_ZDR_CONFIRMED": "true",
            "GROQ_FREE_PLAN_CONFIRMED": "true",
        }, clear=False):
            self.assertTrue(file_pipeline.groq_provider_ready())

    def test_raw_media_providers_require_separate_privacy_confirmation(self):
        with patch.dict(os.environ, {"CLOUDFLARE_VISION_PRIVACY_CONFIRMED": "false"}, clear=False):
            self.assertFalse(cloudflare_provider.cloudflare_provider_ready("vision"))
        with patch.dict(os.environ, {"CLOUDFLARE_AUDIO_PRIVACY_CONFIRMED": "false"}, clear=False):
            self.assertFalse(cloudflare_provider.cloudflare_provider_ready("audio"))
        with patch.dict(os.environ, {
            "GROQ_API_KEY": "test-groq-key",
            "GROQ_ZDR_CONFIRMED": "true",
            "GROQ_FREE_PLAN_CONFIRMED": "true",
            "GROQ_AUDIO_PRIVACY_CONFIRMED": "false",
        }, clear=False):
            self.assertFalse(file_pipeline.groq_provider_ready("audio"))
            self.assertFalse(file_pipeline.groq_provider_ready("vision"))
        with patch.dict(os.environ, {
            "GROQ_API_KEY": "test-groq-key",
            "GROQ_ZDR_CONFIRMED": "true",
            "GROQ_FREE_PLAN_CONFIRMED": "true",
            "GROQ_AUDIO_PRIVACY_CONFIRMED": "true",
        }, clear=False):
            self.assertTrue(file_pipeline.groq_provider_ready("audio"))
            self.assertFalse(file_pipeline.groq_provider_ready("vision"))

    def test_gpt_oss_20b_uses_account_scoped_openai_compatible_endpoint(self):
        answer = asyncio.run(cloudflare_provider.cloudflare_chat_completion(
            [{"role": "user", "content": "سلام"}],
            response_format={"type": "json_object"},
        ))

        self.assertIn("خلاصه", answer)
        request = FakeAsyncClient.calls[-1]
        self.assertEqual(
            request["url"],
            "https://api.cloudflare.com/client/v4/accounts/account-test/ai/v1/chat/completions",
        )
        self.assertEqual(request["headers"]["Authorization"], "Bearer token-test-only")
        self.assertEqual(request["headers"]["cf-aig-gateway-id"], "default")
        self.assertEqual(request["headers"]["cf-aig-collect-log"], "false")
        self.assertEqual(request["headers"]["cf-aig-collect-log-payload"], "false")
        self.assertEqual(request["json"]["model"], "@cf/openai/gpt-oss-20b")
        self.assertEqual(request["json"]["response_format"], {"type": "json_object"})

    def test_product_review_model_can_override_bulk_text_model(self):
        answer = asyncio.run(cloudflare_provider.cloudflare_chat_completion(
            [{"role": "user", "content": "بررسی محصول"}],
            model="@cf/openai/gpt-oss-120b",
        ))

        self.assertIn("خلاصه", answer)
        self.assertEqual(FakeAsyncClient.calls[-1]["json"]["model"], "@cf/openai/gpt-oss-120b")

    def test_file_text_analysis_prefers_cloudflare_without_groq_zdr(self):
        result = asyncio.run(file_pipeline.analyze_extracted_content(
            "این متن برای بررسی دقیق محصول است.",
            {"detected_file_type": "text"},
        ))

        self.assertEqual(result["analysis_status"], "completed")
        self.assertEqual(result["analysis_provider"], "cloudflare")
        request = [call for call in FakeAsyncClient.calls if call["url"].endswith("/ai/v1/chat/completions")][-1]
        self.assertEqual(request["json"]["model"], "@cf/openai/gpt-oss-20b")
        self.assertEqual(request["headers"]["Authorization"], "Bearer token-test-only")

    def test_moondream_vision_receives_a_bounded_data_uri_and_returns_caption(self):
        image_stream = BytesIO()
        Image.new("RGB", (24, 24), "white").save(image_stream, format="JPEG")

        result = asyncio.run(file_pipeline.analyze_image_with_cloudflare(
            image_stream.getvalue(),
            "image/jpeg",
            {"title": "تصویر محصول"},
        ))

        self.assertIn("تصویر شامل", result)
        request = [call for call in FakeAsyncClient.calls if "/ai/run/@cf/moondream/" in call["url"]][-1]
        self.assertIn("/ai/run/@cf/moondream/moondream3.1-9B-A2B", request["url"])
        self.assertEqual(request["headers"]["cf-aig-gateway-id"], "default")
        self.assertEqual(request["headers"]["cf-aig-collect-log-payload"], "false")
        self.assertTrue(request["json"]["image"].startswith("data:image/jpeg;base64,"))
        self.assertEqual(request["json"]["task"], "query")

    def test_whisper_transcription_sends_audio_as_base64_without_filename(self):
        audio = b"fake-audio-bytes"
        with patch("file_pipeline._estimate_cloudflare_audio_neurons", return_value=100):
            text, truncated = asyncio.run(file_pipeline.transcribe_audio_with_cloudflare(
                audio,
                "private-original-name.wav",
            ))

        self.assertEqual(text, "متن صوت فارسی")
        self.assertFalse(truncated)
        request = [call for call in FakeAsyncClient.calls if "/ai/run/@cf/openai/whisper-large-v3-turbo" in call["url"]][-1]
        self.assertIn("/ai/run/@cf/openai/whisper-large-v3-turbo", request["url"])
        self.assertEqual(request["headers"]["cf-aig-gateway-id"], "default")
        self.assertEqual(request["headers"]["cf-aig-collect-log-payload"], "false")
        self.assertEqual(request["json"]["audio"], base64.b64encode(audio).decode("ascii"))
        self.assertNotIn("private-original-name", json.dumps(request["json"]))

    def test_file_analysis_does_not_accept_a_provider_rate_limited_result(self):
        FakeAsyncClient.response_factory = lambda url, headers, payload: FakeResponse(
            {"success": False, "errors": [{"message": "rate limited"}]},
            status_code=429,
            url=url,
        )
        result = asyncio.run(file_pipeline.analyze_extracted_content(
            "این متن باید پس از بازنشانی سهمیه دوباره بررسی شود.",
            {"detected_file_type": "text"},
        ))
        self.assertEqual(result["analysis_status"], "failed")
        self.assertEqual(result["successful_analysis_batches"], 0)

    def test_provider_broker_requires_https_for_public_hosts_and_blocks_metadata_ip(self):
        from provider_broker import broker_configured

        with patch.dict(os.environ, {
            "PRODUCT_AI_BROKER_TOKEN": "broker-secret",
            "PRODUCT_AI_BROKER_URL": "http://public.example/api/internal/product-ai",
        }, clear=False):
            self.assertFalse(broker_configured())
        with patch.dict(os.environ, {
            "PRODUCT_AI_BROKER_URL": "http://169.254.169.254/api/internal/product-ai",
        }, clear=False):
            self.assertFalse(broker_configured())
        with patch.dict(os.environ, {
            "PRODUCT_AI_BROKER_URL": "https://169.254.169.254/api/internal/product-ai",
        }, clear=False):
            self.assertFalse(broker_configured())
        with patch.dict(os.environ, {
            "PRODUCT_AI_BROKER_URL": "https://localhost/api/internal/product-ai",
        }, clear=False):
            self.assertFalse(broker_configured())
        with patch.dict(os.environ, {
            "PRODUCT_AI_BROKER_URL": "https://127.0.0.1/api/internal/product-ai",
        }, clear=False):
            self.assertFalse(broker_configured())
        with patch.dict(os.environ, {
            "PRODUCT_AI_BROKER_URL": "https://metadata.google.internal/api/internal/product-ai",
        }, clear=False):
            self.assertFalse(broker_configured())
        with patch.dict(os.environ, {
            "PRODUCT_AI_BROKER_URL": "http://127.0.0.1:8001/api/internal/product-ai",
        }, clear=False):
            self.assertTrue(broker_configured())
        with patch.dict(os.environ, {
            "PRODUCT_AI_BROKER_URL": "https://farast.example/api/internal/product-ai",
        }, clear=False):
            self.assertTrue(broker_configured())

    def test_cloudflare_daily_neuron_quota_error_is_detected_without_logging_body(self):
        import httpx
        from provider_broker import is_cloudflare_daily_quota_error

        response = httpx.Response(
            400,
            json={"errors": [{"message": "Daily Neuron quota exceeded"}]},
            request=httpx.Request("POST", "https://provider.test"),
        )
        self.assertTrue(is_cloudflare_daily_quota_error({"provider": "cloudflare"}, response))
        self.assertFalse(is_cloudflare_daily_quota_error({"provider": "groq"}, response))

    def test_provider_rate_limit_headers_are_reduced_to_safe_numeric_metadata(self):
        from provider_broker import rate_limit_snapshot

        limits = rate_limit_snapshot({
            "x-ratelimit-limit-requests": "30",
            "x-ratelimit-remaining-requests": "0",
            "x-ratelimit-limit-tokens": "6000",
            "x-ratelimit-remaining-tokens": "120",
            "x-ratelimit-reset-requests": "1m30s",
            "x-private-debug": "must-not-be-persisted",
        })
        self.assertEqual(limits["requests_limit"], 30)
        self.assertEqual(limits["requests_remaining"], 0)
        self.assertEqual(limits["tokens_remaining"], 120)
        self.assertEqual(limits["reset_seconds"], 90)
        self.assertNotIn("x-private-debug", limits)

    def test_cloudflare_rate_limit_is_not_hidden_as_a_success(self):
        FakeAsyncClient.response_factory = lambda url, headers, payload: FakeResponse(
            {"success": False, "errors": [{"message": "rate limited"}]},
            status_code=429,
            url=url,
        )
        with self.assertRaises(httpx.HTTPStatusError):
            asyncio.run(cloudflare_provider.cloudflare_chat_completion(
                [{"role": "user", "content": "سلام"}],
            ))


if __name__ == "__main__":
    unittest.main()
