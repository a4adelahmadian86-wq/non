from __future__ import annotations

import asyncio
import os
import unittest
from unittest.mock import AsyncMock, patch

from httpx import ReadTimeout, Request, Response


class ProviderFailureHandlingTests(unittest.TestCase):
    def setUp(self):
        patch("file_pipeline.broker_configured", return_value=True).start()
        patch("file_pipeline.broker_lease", new_callable=AsyncMock, return_value={
            "request_id": "00000000-0000-4000-8000-000000000001",
            "provider": "groq",
            "api_key": "broker-groq-key",
            "model": "openai/gpt-oss-20b",
            "capability": "text",
        }).start()
        patch("file_pipeline.broker_report", new_callable=AsyncMock).start()
        patch("file_pipeline.broker_chat_endpoint", return_value=(
            "https://api.groq.com/openai/v1/chat/completions",
            {"Authorization": "Bearer broker-groq-key"},
            "openai/gpt-oss-20b",
        )).start()
        patch("file_pipeline.broker_extract_usage", return_value=(10, 5)).start()
        patch("file_pipeline.broker_rate_limit_snapshot", return_value={}).start()
        patch("file_pipeline.broker_quota_exhausted", return_value=False).start()

    def tearDown(self):
        patch.stopall()

    def test_groq_vision_uses_broker_lease_and_reports_usage(self):
        import base64
        import file_pipeline
        from file_pipeline import analyze_image_with_cloudflare

        file_pipeline.broker_lease.return_value = {
            "request_id": "00000000-0000-4000-8000-000000000002",
            "provider": "groq",
            "api_key": "broker-groq-vision-key",
            "model": "qwen/qwen3.8-27b",
            "capability": "vision",
        }
        image_bytes = base64.b64decode(
            "iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAF0lEQVR4nGNgIAP8JxqNahjVMNAaSAIAy7HDPardu7cAAAAASUVORK5CYII="
        )
        response = Response(
            200,
            json={
                "choices": [{"message": {"content": "تصویر یک مربع قرمز است."}}],
                "usage": {"prompt_tokens": 2300, "completion_tokens": 80},
            },
            request=Request("POST", "https://api.groq.com/openai/v1/chat/completions"),
        )
        with patch("file_pipeline.httpx.AsyncClient.post", new_callable=AsyncMock, return_value=response) as provider_request:
            result = asyncio.run(analyze_image_with_cloudflare(image_bytes, "image/png", {"title": "test"}))

        self.assertIn("مربع قرمز", result)
        file_pipeline.broker_lease.assert_awaited_once_with("vision", estimated_tokens=5000)
        payload = provider_request.await_args.kwargs["json"]
        self.assertEqual(payload["model"], "qwen/qwen3.8-27b")
        self.assertTrue(payload["messages"][0]["content"][1]["image_url"]["url"].startswith("data:image/png;base64,"))
        file_pipeline.broker_report.assert_awaited_once()
        report = file_pipeline.broker_report.await_args.kwargs
        self.assertEqual(report["input_tokens"], 2300)
        self.assertEqual(report["output_tokens"], 80)

    def test_provider_timeout_is_recorded_as_failed_analysis_without_crashing(self):
        from file_pipeline import analyze_extracted_content

        with patch(
            "file_pipeline.httpx.AsyncClient.post",
            new_callable=AsyncMock,
            side_effect=ReadTimeout("provider timeout"),
        ) as provider_request:
            result = asyncio.run(analyze_extracted_content("متن قابل بررسی", {}))

        self.assertEqual(result["analysis_status"], "failed")
        self.assertEqual(result["analysis_batch_count"], 1)
        self.assertEqual(result["successful_analysis_batches"], 0)
        self.assertEqual(result["failed_analysis_batches"], 1)
        self.assertEqual(result["analysis_failure_categories"], {"provider_network_error": 3})
        self.assertEqual(provider_request.await_count, 3)

    def test_provider_rate_limit_retries_with_bounded_delay_and_records_failure(self):
        from file_pipeline import analyze_extracted_content

        provider_response = Response(
            429,
            request=Request("POST", "https://api.groq.com/openai/v1/chat/completions"),
        )
        with patch.dict(os.environ, {
            "GROQ_API_KEY": "test-groq-key",
            "GROQ_ZDR_CONFIRMED": "true",
        }, clear=False), patch(
            "file_pipeline.groq_provider_ready", return_value=True
        ), patch(
            "file_pipeline.asyncio.sleep",
            new_callable=AsyncMock,
        ) as retry_sleep, patch(
            "file_pipeline.httpx.AsyncClient.post",
            new_callable=AsyncMock,
            return_value=provider_response,
        ) as provider_request:
            result = asyncio.run(analyze_extracted_content("متن قابل بررسی", {}))

        self.assertEqual(result["analysis_status"], "failed")
        self.assertEqual(result["failed_analysis_batches"], 1)
        self.assertEqual(result["analysis_failure_categories"], {"provider_rate_limited": 3})
        self.assertEqual(provider_request.await_count, 3)
        self.assertEqual(retry_sleep.await_count, 2)
        retry_sleep.assert_awaited_with(30)


if __name__ == "__main__":
    unittest.main()
