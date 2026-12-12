from __future__ import annotations

import json
import os
import unittest
from unittest.mock import AsyncMock, patch

import httpx

from file_pipeline import analyze_extracted_content, analyze_image_with_cloudflare, analyze_image_with_groq, groq_provider_ready, transcribe_audio_with_groq


class _FakeResponse:
    def __init__(self, status_code: int, payload: dict | None = None):
        self.status_code = status_code
        self._payload = payload or {}
        self.request = httpx.Request("POST", "https://provider.invalid")

    def raise_for_status(self):
        if self.status_code >= 400:
            response = httpx.Response(self.status_code, request=self.request)
            raise httpx.HTTPStatusError("provider error", request=self.request, response=response)

    def json(self):
        return self._payload


class _FakeAsyncClient:
    responses: list[_FakeResponse] = []
    calls: list[dict] = []
    call_count = 0

    def __init__(self, *args, **kwargs):
        type(self).call_count = 0
        type(self).calls = []

    async def __aenter__(self):
        return self

    async def __aexit__(self, exc_type, exc, traceback):
        return False

    async def post(self, url, **kwargs):
        type(self).calls.append({"url": url, **kwargs})
        response = type(self).responses[type(self).call_count]
        type(self).call_count += 1
        return response


def _success_response():
    model_json = json.dumps({
        "summary": "تحلیل انجام شد",
        "findings": [],
        "sample_pages": [],
        "sample_sheets": [],
        "facts": [],
    }, ensure_ascii=False)
    return _FakeResponse(200, {"choices": [{"message": {"content": model_json}}]})


class ProductSupervisorProviderDiagnosticsTests(unittest.IsolatedAsyncioTestCase):
    def setUp(self):
        self.broker_configured = patch("file_pipeline.broker_configured", return_value=True)
        self.broker_configured_mock = self.broker_configured.start()
        self.broker_lease = patch("file_pipeline.broker_lease", new_callable=AsyncMock, side_effect=self._lease)
        self.broker_lease_mock = self.broker_lease.start()
        self.broker_report = patch("file_pipeline.broker_report", new_callable=AsyncMock)
        self.broker_report_mock = self.broker_report.start()
        self.broker_chat = patch(
            "file_pipeline.broker_chat_endpoint",
            return_value=("https://api.groq.com/openai/v1/chat/completions", {"Authorization": "Bearer broker-groq-key"}, "openai/gpt-oss-20b"),
        )
        self.broker_chat.start()
        self.broker_usage = patch("file_pipeline.broker_extract_usage", return_value=(100, 20))
        self.broker_usage.start()
        self.broker_limits = patch("file_pipeline.broker_rate_limit_snapshot", return_value={})
        self.broker_limits.start()
        self.broker_quota = patch("file_pipeline.broker_quota_exhausted", return_value=False)
        self.broker_quota.start()

    def tearDown(self):
        patch.stopall()

    async def _lease(self, capability, **kwargs):
        return {
            "request_id": "00000000-0000-4000-8000-000000000001",
            "provider": "groq",
            "api_key": "broker-groq-key",
            "model": "whisper-large-v3-turbo" if capability == "audio" else "openai/gpt-oss-20b",
            "capability": capability,
        }

    async def test_missing_groq_key_is_reported_as_not_configured(self):
        self.broker_configured_mock.return_value = False
        with patch.dict(os.environ, {"GROQ_API_KEY": "legacy-key"}, clear=False):
            result = await analyze_extracted_content("متن محصول", {})
        self.assertEqual(result["analysis_status"], "not_configured")

    async def test_file_analyzer_uses_groq_not_gemini(self):
        _FakeAsyncClient.responses = [_success_response()]
        with patch.dict(os.environ, {
            "GEMINI_API_KEY": "must-not-be-used",
        }, clear=False):
            with patch("file_pipeline.httpx.AsyncClient", _FakeAsyncClient):
                result = await analyze_extracted_content("متن محرمانه آزمایشی", {"detected_file_type": "txt"})

        self.assertEqual(result["analysis_status"], "completed")
        call = _FakeAsyncClient.calls[0]
        self.assertEqual(call["url"], "https://api.groq.com/openai/v1/chat/completions")
        self.assertEqual(call["headers"]["Authorization"], "Bearer broker-groq-key")
        self.assertEqual(call["json"]["model"], "openai/gpt-oss-20b")

    async def test_gemini_lease_is_rejected_before_raw_file_content_is_sent(self):
        _FakeAsyncClient.calls = []
        self.broker_lease_mock.side_effect = None
        self.broker_lease_mock.return_value = {
            "request_id": "00000000-0000-4000-8000-000000000003",
            "provider": "gemini",
            "api_key": "must-not-be-used",
            "model": "gemini-3.8-flash",
            "capability": "text",
        }
        result = await analyze_extracted_content("محتوای محرمانه فایل", {})
        self.assertEqual(result["analysis_status"], "failed")
        self.assertEqual(result["analysis_failure_categories"], {"provider_policy_blocked": 1})
        self.assertEqual(_FakeAsyncClient.calls, [])

    async def test_unapproved_provider_account_is_rejected_by_broker_before_file_submission(self):
        _FakeAsyncClient.calls = []
        self.broker_lease_mock.side_effect = RuntimeError("no_eligible_ai_provider_capacity")
        with patch.dict(os.environ, {"GROQ_API_KEY": "legacy-key", "GROQ_ZDR_CONFIRMED": ""}, clear=False):
            result = await analyze_extracted_content("متن محرمانه", {})
        self.assertEqual(result["analysis_status"], "failed")
        self.assertEqual(_FakeAsyncClient.calls, [])
        self.assertFalse(groq_provider_ready())

    async def test_legacy_audio_alias_returns_incomplete_when_no_zdr_approved_provider_exists(self):
        _FakeAsyncClient.calls = []
        self.broker_lease_mock.side_effect = RuntimeError("no_eligible_ai_provider_capacity")
        result = await transcribe_audio_with_groq(b"audio-bytes", "sample.wav")
        self.assertEqual(result, ("", False))
        self.assertEqual(_FakeAsyncClient.calls, [])

    async def test_groq_image_and_audio_are_blocked_until_zdr_is_confirmed(self):
        _FakeAsyncClient.calls = []
        self.broker_lease_mock.side_effect = RuntimeError("no_eligible_ai_provider_capacity")
        with patch.dict(os.environ, {"GROQ_API_KEY": "legacy-key", "GROQ_ZDR_CONFIRMED": ""}, clear=False):
            with patch("file_pipeline.httpx.AsyncClient", _FakeAsyncClient):
                image_result = await analyze_image_with_groq(b"image-bytes", "image/jpeg")
                audio_result = await transcribe_audio_with_groq(b"audio-bytes", "sample.wav")

        self.assertEqual(image_result, "")
        self.assertEqual(audio_result, ("", False))
        self.assertEqual(_FakeAsyncClient.calls, [])

    async def test_image_context_is_redacted_before_provider_submission(self):
        context = {
            "product_title": "محصول آزمایشی با تماس 09121234567",
            "category": "person@example.com",
        }
        _FakeAsyncClient.responses = [_FakeResponse(200, {"success": True, "result": {"answer": "تصویر آزمایشی"}})]
        self.broker_lease_mock.side_effect = None
        self.broker_lease_mock.return_value = {
            "request_id": "00000000-0000-4000-8000-000000000002",
            "provider": "cloudflare",
            "account_identifier": "0123456789abcdef0123456789abcdef",
            "api_key": "broker-cloudflare-key",
            "model": "@cf/moondream/moondream3.1-9B-A2B",
            "capability": "vision",
        }
        with patch("file_pipeline.httpx.AsyncClient", _FakeAsyncClient):
            await analyze_image_with_cloudflare(b"fake-image-bytes", "image/png", context)

        self.assertEqual(len(_FakeAsyncClient.calls), 1)
        provider_text = _FakeAsyncClient.calls[0]["json"]["question"]
        self.assertNotIn("09121234567", provider_text)
        self.assertNotIn("person@example.com", provider_text)
        self.assertIn("[REDACTED]", provider_text)

    async def test_audio_provider_receives_generic_filename_not_user_filename(self):
        _FakeAsyncClient.responses = [_FakeResponse(200, {"text": "رونویسی آزمایشی"})]
        with patch("file_pipeline.httpx.AsyncClient", _FakeAsyncClient):
            result = await transcribe_audio_with_groq(b"audio-bytes", "private-customer-name.wav")

        self.assertEqual(result, ("رونویسی آزمایشی", False))
        self.assertEqual(_FakeAsyncClient.calls[0]["files"]["file"][0], "upload.audio")

    async def test_cloudflare_audio_with_unknown_duration_fails_over_without_unmetered_inference(self):
        _FakeAsyncClient.responses = [_FakeResponse(200, {"text": "رونویسی جایگزین"})]
        cloudflare_lease = {
            "request_id": "00000000-0000-4000-8000-000000000004",
            "provider": "cloudflare",
            "account_identifier": "0123456789abcdef0123456789abcdef",
            "api_key": "cloudflare-key",
            "model": "@cf/openai/whisper-large-v3-turbo",
            "capability": "audio",
        }
        groq_lease = {
            "request_id": "00000000-0000-4000-8000-000000000005",
            "provider": "groq",
            "api_key": "groq-key",
            "model": "whisper-large-v3-turbo",
            "capability": "audio",
        }
        self.broker_lease_mock.side_effect = [cloudflare_lease, groq_lease]
        with patch("file_pipeline.httpx.AsyncClient", _FakeAsyncClient):
            result = await transcribe_audio_with_groq(b"not-a-wav-container", "private-name.mp3")

        self.assertEqual(result, ("رونویسی جایگزین", False))
        self.assertEqual(_FakeAsyncClient.calls[0]["url"], "https://api.groq.com/openai/v1/audio/transcriptions")
        self.assertEqual(_FakeAsyncClient.calls[0]["files"]["file"][0], "upload.audio")

    async def test_all_provider_batches_failing_is_not_silent_success(self):
        _FakeAsyncClient.responses = [_FakeResponse(429), _FakeResponse(503), _FakeResponse(503), _FakeResponse(429), _FakeResponse(503), _FakeResponse(503)]
        with patch.dict(os.environ, {"GROQ_API_KEY": "test-key", "GROQ_ZDR_CONFIRMED": "true"}, clear=False):
            with patch("file_pipeline.httpx.AsyncClient", _FakeAsyncClient):
                result = await analyze_extracted_content("x" * 24_001, {})

        self.assertEqual(result["analysis_status"], "failed")
        self.assertEqual(result["successful_analysis_batches"], 0)
        self.assertEqual(result["failed_analysis_batches"], 2)
        self.assertEqual(result["analysis_failure_categories"]["provider_rate_limited"], 2)
        self.assertEqual(result["analysis_failure_categories"]["provider_unavailable"], 4)

    async def test_partial_provider_failure_is_reported_with_batch_counts(self):
        _FakeAsyncClient.responses = [_success_response(), _FakeResponse(503), _FakeResponse(503), _FakeResponse(503)]
        with patch.dict(os.environ, {"GROQ_API_KEY": "test-key", "GROQ_ZDR_CONFIRMED": "true"}, clear=False):
            with patch("file_pipeline.httpx.AsyncClient", _FakeAsyncClient):
                result = await analyze_extracted_content("x" * 24_001, {})

        self.assertEqual(result["analysis_status"], "partial")
        self.assertEqual(result["analysis_batch_count"], 2)
        self.assertEqual(result["successful_analysis_batches"], 1)
        self.assertEqual(result["failed_analysis_batches"], 1)
        self.assertEqual(result["analysis_failure_categories"]["provider_unavailable"], 3)

    async def test_xlsx_sample_sheet_recommendations_are_returned_as_names(self):
        model_json = json.dumps({
            "summary": "برگه‌ها بررسی شدند",
            "findings": [],
            "sample_pages": [],
            "sample_sheets": ["گزارش فروش"],
            "facts": [],
        }, ensure_ascii=False)
        _FakeAsyncClient.responses = [_FakeResponse(200, {"choices": [{"message": {"content": model_json}}]})]
        with patch.dict(os.environ, {"GROQ_API_KEY": "test-key", "GROQ_ZDR_CONFIRMED": "true"}, clear=False):
            with patch("file_pipeline.httpx.AsyncClient", _FakeAsyncClient):
                result = await analyze_extracted_content("برگه: گزارش فروش\nفروردین | 10", {"detected_file_type": "xlsx"})

        self.assertEqual(result["sample_sheets"], ["گزارش فروش"])


if __name__ == "__main__":
    unittest.main()
