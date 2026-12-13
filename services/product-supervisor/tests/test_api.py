from __future__ import annotations

import asyncio
import io
import json
import httpx
import threading
import os
import unittest
from unittest.mock import AsyncMock, patch

from fastapi.testclient import TestClient
from httpx import ASGITransport, AsyncClient
from docx import Document
from docx.shared import Inches
from PIL import Image
from pypdf import PdfWriter

from main import app, validate_evidence_facts


class ProductSupervisorFileApiTests(unittest.TestCase):
    def setUp(self):
        self.client = TestClient(app)
        self.env = patch.dict(os.environ, {
            "SUPERVISOR_API_TOKEN": "test-token",
            "SUPERVISOR_EXTERNAL_AI_ENABLED": "false",
            "SUPERVISOR_OFFLINE_MODE": "true",
            "CLOUDFLARE_FREE_PLAN_CONFIRMED": "false",
            "GROQ_FREE_PLAN_CONFIRMED": "false",
            "GEMINI_FREE_PLAN_CONFIRMED": "false",
            "GEMINI_PRIVACY_REVIEW_CONFIRMED": "false",
        }, clear=False)
        self.env.start()

    def tearDown(self):
        self.env.stop()

    def test_missing_offline_mode_defaults_to_safe_offline_processing(self):
        from main import _offline_mode_enabled
        with patch.dict(os.environ, {}, clear=True):
            self.assertTrue(_offline_mode_enabled())

    def test_cpu_bound_file_inspection_does_not_block_the_asgi_event_loop(self):
        from file_pipeline import Inspection

        heartbeat_observed = []
        loop_holder = {}

        def slow_inspection(*args, **kwargs):
            heartbeat = threading.Event()
            loop_holder["loop"].call_soon_threadsafe(loop_holder["loop"].call_later, 0.03, heartbeat.set)
            heartbeat_observed.append(heartbeat.wait(0.2))
            return Inspection(
                detected_type="text",
                extracted_text="متن آزمایشی",
                warnings=[],
                upstream_scan_status="clean",
            )

        async def exercise():
            loop_holder["loop"] = asyncio.get_running_loop()
            async with AsyncClient(
                transport=ASGITransport(app=app),
                base_url="http://test",
            ) as client:
                with patch.dict(os.environ, {
                    "GROQ_API_KEY": "",
                    "GROQ_ZDR_CONFIRMED": "",
                    "GEMINI_API_KEY": "",
                }, clear=False), patch("file_pipeline.inspect_file", side_effect=slow_inspection):
                    response = await client.post(
                        "/v1/reviews/files",
                        headers={"Authorization": "Bearer test-token"},
                        data={
                            "product_id": "p-threadpool",
                            "product_title": "آزمون پردازش هم‌زمان",
                            "product_type": "digital_file",
                            "primary_scan_status": "clean",
                        },
                        files={"file": ("slow.txt", b"content", "text/plain")},
                    )
            return response

        response = asyncio.run(exercise())

        self.assertEqual(response.status_code, 200, response.text)
        self.assertEqual(heartbeat_observed, [True])



    def test_document_facts_require_exact_source_evidence_and_use_server_locator(self):
        source_chunks = [{
            "locator": {"page": 7, "reader_page": 7},
            "content_text": "این کتاب شامل هشت فصل آموزشی است.",
        }]
        facts = [
            {
                "fact_type": "quantity",
                "fact_key": "تعداد فصل‌ها",
                "fact_value": "هشت فصل",
                "evidence": "این کتاب شامل هشت فصل آموزشی است.",
                "locator": {"page": 999},
            },
            {
                "fact_type": "quantity",
                "fact_key": "تعداد صفحات",
                "fact_value": "۹۹۹ صفحه",
                "evidence": "این کتاب ۹۹۹ صفحه دارد.",
            },
        ]

        accepted = validate_evidence_facts(facts, source_chunks)

        self.assertEqual(len(accepted), 1)
        self.assertEqual(accepted[0]["verification_status"], "evidence_backed")
        self.assertEqual(accepted[0]["locator"]["page"], 7)
        self.assertNotEqual(accepted[0]["locator"]["page"], 999)

    def test_file_review_requires_bearer_token(self):
        response = self.client.post(
            "/v1/reviews/files",
            data={"product_id": "p-1", "product_title": "عنوان آزمایشی", "product_type": "digital_file", "primary_scan_status": "clean"},
            files={"file": ("description.txt", "متن محصول".encode(), "text/plain")},
        )
        self.assertEqual(response.status_code, 401)

    def test_file_review_never_authorizes_publication(self):
        with patch.dict(os.environ, {"GEMINI_API_KEY": "AIza-test-only-not-a-real-key", "GROQ_API_KEY": "", "GROQ_ZDR_CONFIRMED": ""}):
            response = self.client.post(
                "/v1/reviews/files",
                headers={"Authorization": "Bearer test-token"},
                data={
                    "product_id": "p-1",
                    "product_title": "عنوان آزمایشی",
                    "product_type": "digital_file",
                    "primary_scan_status": "clean",
                    "category_name": "آموزشی",
                    "tags_json": '["آموزش"]',
                },
                files={"file": ("description.txt", "متن محصول".encode(), "text/plain")},
            )
        self.assertEqual(response.status_code, 200)
        body = response.json()
        self.assertFalse(body["publication_authorized"])
        self.assertFalse(body["automated_publication"])
        self.assertEqual(body["inspection"]["detected_type"], "text")
        self.assertEqual(body["security_gate"], "upstream_scan_verified")
        self.assertEqual(body["inspection"]["upstream_scan_status"], "clean")
        self.assertEqual(body["provider_status"]["gladia"], "disabled")
        self.assertEqual(body["provider_status"]["gemini"], "not_requested")
        self.assertEqual(body["provider_status"]["groq_text"], "not_requested")
        self.assertTrue(any("حالت آفلاین فعال است" in warning for warning in body["warnings"]))
        self.assertEqual(body["analysis_batch_count"], 0)
        self.assertEqual(body["failed_analysis_batches"], 0)
        self.assertEqual(body["processing_mode"], "offline_structural_only")


    def test_mixed_document_images_fail_closed_without_groq_zdr_and_never_use_gemini(self):
        image_stream = io.BytesIO()
        Image.new("RGB", (32, 32), "white").save(image_stream, format="PNG")
        document = Document()
        document.add_paragraph("متن راهنمای محصول")
        document.add_picture(io.BytesIO(image_stream.getvalue()), width=Inches(1))
        source = io.BytesIO()
        document.save(source)

        with patch.dict(os.environ, {
            "GEMINI_API_KEY": "AIza-test-only-not-a-real-key",
            "GROQ_API_KEY": "test-groq-key",
            "GROQ_ZDR_CONFIRMED": "",
        }, clear=False), patch("file_pipeline.analyze_image_with_cloudflare", new_callable=AsyncMock) as vision, patch(
            "file_pipeline.analyze_extracted_content", new_callable=AsyncMock
        ) as text_review:
            response = self.client.post(
                "/v1/reviews/files",
                headers={"Authorization": "Bearer test-token"},
                data={
                    "product_id": "p-mixed",
                    "product_title": "عنوان آزمایشی",
                    "product_type": "digital_file",
                    "primary_scan_status": "clean",
                },
                files={"file": ("mixed.docx", source.getvalue(), "application/vnd.openxmlformats-officedocument.wordprocessingml.document")},
            )

        self.assertEqual(response.status_code, 200)
        body = response.json()
        self.assertEqual(body["provider_status"]["gemini"], "not_requested")
        self.assertEqual(body["provider_status"]["groq_vision"], "disabled_offline")
        self.assertEqual(body["provider_status"]["groq_text"], "not_requested")
        self.assertEqual(body["inspection"]["embedded_image_count"], 1)
        self.assertTrue(body["inspection"]["visual_review_required"])
        self.assertTrue(body["inspection"]["visual_inventory_complete"])
        self.assertFalse(body["publication_authorized"])
        vision.assert_not_awaited()
        text_review.assert_not_awaited()

    def test_visual_report_is_redacted_before_persistence_and_content_generation(self):
        image_stream = io.BytesIO()
        Image.new("RGB", (32, 32), "white").save(image_stream, format="PNG")
        document = Document()
        document.add_paragraph("متن راهنمای محصول")
        document.add_picture(io.BytesIO(image_stream.getvalue()), width=Inches(1))
        source = io.BytesIO()
        document.save(source)

        review = {
            "analysis_status": "completed",
            "analysis_batch_count": 1,
            "successful_batches": 1,
            "failed_batches": 0,
            "summary": "راهنمای محصول با بسته‌بندی مشخص",
            "findings": [],
            "facts": [],
            "sample_pages": [],
        }
        with patch.dict(os.environ, {
            "SUPERVISOR_EXTERNAL_AI_ENABLED": "true",
            "SUPERVISOR_OFFLINE_MODE": "false",
            "CLOUDFLARE_FREE_PLAN_CONFIRMED": "true",
            "CLOUDFLARE_VISION_PRIVACY_CONFIRMED": "true",
            "CLOUDFLARE_ACCOUNT_ID": "test-cloudflare-account",
            "CLOUDFLARE_API_TOKEN": "test-cloudflare-token",
            "CLOUDFLARE_VISION_MODEL": "@cf/moondream/moondream3.1-9B-A2B",
            "PRODUCT_AI_BROKER_URL": "https://farast.example/api/internal/product-ai",
            "PRODUCT_AI_BROKER_TOKEN": "broker-test-token",
        }, clear=False), patch("main.broker_configured", return_value=True), patch("file_pipeline.analyze_image_with_cloudflare", new_callable=AsyncMock) as vision, patch(
            "file_pipeline.analyze_extracted_content", new_callable=AsyncMock, return_value=review
        ):
            vision.return_value = "روی تصویر شماره تماس 09121234567 درج شده است."
            response = self.client.post(
                "/v1/reviews/files",
                headers={"Authorization": "Bearer test-token"},
                data={
                    "product_id": "p-visual-redaction",
                    "product_title": "عنوان آزمایشی",
                    "product_type": "digital_file",
                    "primary_scan_status": "clean",
                },
                files={"file": ("visual-guide.docx", source.getvalue(), "application/vnd.openxmlformats-officedocument.wordprocessingml.document")},
            )

        self.assertEqual(response.status_code, 200)
        body = response.json()
        self.assertEqual(body["provider_status"]["gemini"], "not_requested")
        self.assertNotIn("09121234567", body["media_reports"]["visual"])
        self.assertIn("[REDACTED]", body["media_reports"]["visual"])
        self.assertNotIn("09121234567", str(body["content_chunks"]))
        self.assertIn("[REDACTED]", str(body["content_chunks"]))
        vision.assert_awaited_once()

    def test_gemini_knowledge_payload_excludes_raw_document_chunks(self):
        from main import minimize_document_knowledge_for_gemini
        report = minimize_document_knowledge_for_gemini({
            "knowledge_status": "available",
            "access_scope": "full_document",
            "sources": [{
                "source_file_id": 4, "source_sha256": "a" * 64,
                "file_name": "customer-name-secret.pdf",
                "summary": "گزارش بررسی‌شده",
                "chunks": [{"content": "متن کامل محرمانه فایل"}],
                "sample_pages": ["متن خام صفحه و محتوای کامل محرمانه"],
                "sample_sheets": [{"rows": [["متن خام شیت محرمانه"]]}],
                "findings": [{"area": "content", "severity": "warning", "title": "نقص", "detail": "گزارش کوتاه", "recommendation": "اصلاح شود"}],
                "facts": [{"type": "feature", "key": "ساختگی", "value": "نباید وارد شود", "evidence": "بدون تأیید", "locator": {}, "verification_status": "unverified"},
                          {"type": "feature", "key": "ویژگی", "value": "مقدار", "evidence": "شاهد کوتاه از سند", "locator": {"page": 3, "sheet": "customer-account-details", "archive_entry": "private/customer-name/secret.pdf"}, "verification_status": "evidence_backed"}],
            }],
        }, lambda value: (value, 0))
        source = report["sources"][0]
        self.assertNotIn("chunks", source)
        self.assertNotIn("source_file_id", source)
        self.assertNotIn("source_sha256", source)
        self.assertNotIn("file_name", source)
        self.assertNotIn("customer-name-secret.pdf", str(report))
        self.assertNotIn("archive_entry", str(report))
        self.assertNotIn("customer-name", str(report))
        self.assertNotIn("customer-account-details", str(report))
        self.assertNotIn("sample_pages", source)
        self.assertNotIn("sample_sheets", source)
        self.assertNotIn("متن کامل محرمانه فایل", str(report))
        self.assertNotIn("متن خام صفحه", str(report))
        self.assertNotIn("متن خام شیت", str(report))
        self.assertEqual(len(source["facts"]), 1)
        self.assertEqual(source["facts"][0]["verification_status"], "evidence_backed")
        self.assertEqual(source["facts"][0]["locator"]["page"], 3)

    def test_legacy_gemini_environment_key_does_not_configure_the_provider_pool(self):
        from provider_broker import broker_configured
        with patch.dict(os.environ, {
            "GEMINI_API_KEY": "gemini-3.8-flash",
            "PRODUCT_AI_BROKER_URL": "",
            "PRODUCT_AI_BROKER_TOKEN": "",
        }, clear=False):
            self.assertFalse(broker_configured())

    def test_docx_reader_source_keeps_semantic_blocks_while_pdf_remains_visual_artifact(self):
        document = Document()
        document.add_heading("فصل ساختاریافته", level=1)
        document.add_paragraph("متن توضیحی")
        table = document.add_table(rows=1, cols=2)
        table.cell(0, 0).text = "عنوان"
        table.cell(0, 1).text = "مقدار"
        docx_stream = io.BytesIO()
        document.save(docx_stream)

        writer = PdfWriter()
        writer.add_blank_page(width=200, height=300)
        pdf_stream = io.BytesIO()
        writer.write(pdf_stream)

        with patch.dict(os.environ, {"GEMINI_API_KEY": "", "GROQ_API_KEY": ""}):
            response = self.client.post(
                "/v1/reviews/files",
                headers={"Authorization": "Bearer test-token"},
                data={
                    "product_id": "p-docx",
                    "product_title": "سند Word",
                    "product_type": "digital_file",
                    "primary_scan_status": "structural_checks_passed",
                },
                files={
                    "file": ("lesson.pdf", pdf_stream.getvalue(), "application/pdf"),
                    "reader_source_file": ("lesson.docx", docx_stream.getvalue(), "application/vnd.openxmlformats-officedocument.wordprocessingml.document"),
                },
            )

        self.assertEqual(response.status_code, 200, response.text)
        body = response.json()
        self.assertEqual(body["inspection"]["detected_type"], "docx")
        self.assertEqual(body["inspection"]["page_count"], 1)
        self.assertEqual(
            [chunk["chunk_type"] for chunk in body["content_chunks"]],
            ["docx_heading", "docx_paragraph", "docx_table_row"],
        )
        self.assertEqual(body["content_chunks"][0]["locator"]["heading_level"], 1)
        self.assertEqual(body["content_chunks"][2]["locator"]["cells"], ["عنوان", "مقدار"])

    def test_product_metadata_review_uses_laravel_managed_provider_lease(self):
        knowledge_sources = [
            {
                "source_type": "pdf",
                "file_name": f"private-secret-{index}.pdf",
                "summary": ("خلاصه بررسی‌شده و محرمانه " * 20),
                "chunks": [{"content": "متن خام محرمانه و نباید ارسال شود"}],
                "findings": [{
                    "area": "content",
                    "severity": "warning",
                    "title": "عنوان نقص " * 20,
                    "detail": "شرح جزئیات نقص " * 30,
                    "recommendation": "پیشنهاد اصلاح " * 20,
                } for _ in range(12)],
                "facts": [{
                    "type": "feature",
                    "key": "ویژگی " * 20,
                    "value": "مقدار مستند " * 30,
                    "evidence": "شاهد کوتاه " * 30,
                    "locator": {"page": fact_index + 1, "archive_entry": "private/secret.pdf"},
                    "verification_status": "evidence_backed",
                } for fact_index in range(40)],
            }
            for index in range(20)
        ]
        response_text = json.dumps({
            "verdict": "approved",
            "score": 92,
            "summary": "اطلاعات محصول برای بررسی کافی است.",
            "findings": [],
        }, ensure_ascii=False)

        class FakeProviderClient:
            calls = []

            def __init__(self, *args, **kwargs):
                pass

            async def __aenter__(self):
                return self

            async def __aexit__(self, *args):
                return False

            async def post(self, url, headers=None, json=None):
                self.calls.append({"url": url, "json": json or {}})
                return httpx.Response(
                    200,
                    json={"choices": [{"message": {"content": response_text}}], "usage": {"prompt_tokens": 10, "completion_tokens": 20}},
                    request=httpx.Request("POST", url),
                )

        lease = {
            "request_id": "00000000-0000-4000-8000-000000000001",
            "provider": "cloudflare",
            "account_identifier": "0123456789abcdef0123456789abcdef",
            "api_key": "lease-only-test-key",
            "model": "@cf/openai/gpt-oss-20b",
        }
        with patch.dict(os.environ, {"SUPERVISOR_OFFLINE_MODE": "false"}, clear=False), patch(
            "main.broker_configured", return_value=True
        ), patch("main.broker_lease", new_callable=AsyncMock, return_value=lease
        ) as broker_lease, patch(
            "main.broker_chat_endpoint",
            return_value=("https://provider.test/chat/completions", {"Authorization": "Bearer lease-only-test-key"}, "@cf/openai/gpt-oss-20b"),
        ), patch("main.broker_extract_usage", return_value=(10, 20)), patch(
            "main.broker_report", new_callable=AsyncMock
        ) as broker_report, patch("main.httpx.AsyncClient", FakeProviderClient):
            response = self.client.post(
                "/v1/reviews/products",
                headers={"Authorization": "Bearer test-token"},
                json={
                    "product_id": "p-cloudflare",
                    "product_type": "digital_file",
                    "title": "محصول آزمایشی",
                    "price_rials": 100000,
                    "category_name": "آموزشی",
                    "short_description": "توضیح کوتاه " * 150,
                    "description": "توضیح کامل محصول " * 400,
                    "instructions": "راهنمای فروشنده " * 100,
                    "tags": [f"tag-{index}-" + ("t" * 80) for index in range(30)],
                    "document_knowledge": {
                        "knowledge_status": "available",
                        "access_scope": "full_document",
                        "sources": knowledge_sources,
                    },
                    "has_clean_primary_file": True,
                    "checks": ["content"],
                },
            )

        self.assertEqual(response.status_code, 200, response.text)
        self.assertEqual(response.json()["model"], "@cf/openai/gpt-oss-20b")
        self.assertEqual(response.json()["verdict"], "approved")
        self.assertNotIn("response_format", FakeProviderClient.calls[0]["json"])
        request_json = FakeProviderClient.calls[0]["json"]
        prompt_json = request_json["messages"][1]["content"]
        prompt = json.loads(prompt_json)
        product = prompt["product"]
        self.assertLessEqual(len(prompt_json), 9500)
        self.assertEqual(request_json["max_tokens"], 1800)
        self.assertEqual(len(product["description"]), 1000)
        self.assertEqual(len(product["short_description"]), 300)
        self.assertEqual(len(product["tags"]), 4)
        self.assertEqual(len(product["document_knowledge"]["sources"]), 4)
        self.assertTrue(product["document_knowledge"]["context_truncated"])
        self.assertEqual(len(product["document_knowledge"]["source_overview"]), 20)
        self.assertNotIn("private-secret-", prompt_json)
        self.assertNotIn("متن خام محرمانه", prompt_json)
        self.assertNotIn("archive_entry", prompt_json)
        broker_lease.assert_awaited_once_with("text", estimated_tokens=7800, purpose="product_metadata_with_file_knowledge")
        broker_report.assert_awaited_once()

    def test_groq_metadata_review_uses_documented_json_object_mode(self):
        response_text = json.dumps({
            "verdict": "approved",
            "score": 90,
            "summary": "بررسی اطلاعات محصول کامل شد.",
            "findings": [],
        }, ensure_ascii=False)

        class FakeProviderClient:
            calls = []

            def __init__(self, *args, **kwargs):
                pass

            async def __aenter__(self):
                return self

            async def __aexit__(self, *args):
                return False

            async def post(self, url, headers=None, json=None):
                self.calls.append({"url": url, "headers": headers or {}, "json": json or {}})
                return httpx.Response(
                    200,
                    json={"choices": [{"message": {"content": response_text}}], "usage": {"prompt_tokens": 10, "completion_tokens": 20}},
                    request=httpx.Request("POST", url),
                )

        lease = {
            "request_id": "00000000-0000-4000-8000-000000000002",
            "provider": "groq",
            "api_key": "groq-lease-only-test-key",
            "model": "openai/gpt-oss-20b",
        }
        with patch.dict(os.environ, {"SUPERVISOR_OFFLINE_MODE": "false"}, clear=False), patch(
            "main.broker_configured", return_value=True
        ), patch("main.broker_lease", new_callable=AsyncMock, return_value=lease
        ) as broker_lease, patch(
            "main.broker_chat_endpoint",
            return_value=("https://api.groq.com/openai/v1/chat/completions", {"Authorization": "Bearer groq-lease-only-test-key"}, "openai/gpt-oss-20b"),
        ), patch("main.broker_extract_usage", return_value=(10, 20)), patch(
            "main.broker_report", new_callable=AsyncMock
        ), patch("main.httpx.AsyncClient", FakeProviderClient):
            response = self.client.post(
                "/v1/reviews/products",
                headers={"Authorization": "Bearer test-token"},
                json={
                    "product_id": "p-groq",
                    "product_type": "digital_file",
                    "title": "محصول آزمایشی",
                    "price_rials": 100000,
                    "has_clean_primary_file": True,
                    "checks": ["content"],
                },
            )

        self.assertEqual(response.status_code, 200, response.text)
        self.assertEqual(
            FakeProviderClient.calls[0]["json"]["response_format"],
            {"type": "json_object"},
        )
        self.assertEqual(
            FakeProviderClient.calls[0]["headers"]["Authorization"],
            "Bearer groq-lease-only-test-key",
        )
        broker_lease.assert_awaited_once_with("text", estimated_tokens=7800, purpose="product_metadata")


    def test_health_does_not_disclose_secret(self):
        response = self.client.get("/health")
        self.assertEqual(response.status_code, 200)
        self.assertNotIn("test-token", response.text)
        self.assertIn("product_ai_broker", response.json()["providers"])
        self.assertFalse(response.json()["provider_policy"]["legacy_direct_env_routing"])


    def test_online_file_review_fails_closed_when_provider_broker_is_missing(self):
        with patch.dict(os.environ, {
            "SUPERVISOR_OFFLINE_MODE": "false",
            "PRODUCT_AI_BROKER_URL": "",
            "PRODUCT_AI_BROKER_TOKEN": "",
        }, clear=False), patch("file_pipeline.inspect_file") as inspect:
            response = self.client.post(
                "/v1/reviews/files",
                headers={"Authorization": "Bearer test-token"},
                data={
                    "product_id": "p-no-broker",
                    "product_title": "آزمون بدون موتور",
                    "product_type": "digital_file",
                    "primary_scan_status": "clean",
                },
                files={"file": ("sample.txt", b"private file content", "text/plain")},
            )

        self.assertEqual(response.status_code, 503)
        inspect.assert_not_called()

    def test_authenticated_readiness_verifies_shared_token_without_provider_call(self):
        with patch.dict(os.environ, {"GEMINI_API_KEY": "", "GROQ_API_KEY": ""}):
            response = self.client.get(
                "/v1/ready",
                headers={"Authorization": "Bearer test-token"},
            )
        self.assertEqual(response.status_code, 200)
        self.assertTrue(response.json()["authenticated"])
        self.assertIn("product_ai_broker", response.json()["providers"])
        self.assertFalse(response.json()["providers"]["product_ai_broker"]["ready_for_text"])
        self.assertFalse(response.json()["providers"]["product_ai_broker"]["ready_for_text"])
        self.assertFalse(response.json()["provider_policy"]["legacy_direct_env_routing"])

    def test_authenticated_readiness_rejects_missing_token(self):
        response = self.client.get("/v1/ready")
        self.assertEqual(response.status_code, 401)



    def test_offline_mode_product_review_returns_manual_review_without_calling_models(self):
        snapshot = {
            "product_id": "p-offline",
            "product_type": "digital_file",
            "title": "محصول در حالت آفلاین",
            "price_rials": 100000,
            "category_name": "آموزشی",
            "has_clean_primary_file": True,
            "checks": ["content", "pricing"],
        }
        with patch.dict(os.environ, {
            "SUPERVISOR_OFFLINE_MODE": "true",
            "CLOUDFLARE_ACCOUNT_ID": "",
            "CLOUDFLARE_API_TOKEN": "",
            "GEMINI_API_KEY": "",
            "PRODUCT_AI_BROKER_URL": "https://farast.example/api/internal/product-ai",
            "PRODUCT_AI_BROKER_TOKEN": "broker-test-token",
        }, clear=False), patch("main.broker_configured", return_value=True) as broker:
            response = self.client.post(
                "/v1/reviews/products",
                headers={"Authorization": "Bearer test-token"},
                json=snapshot,
            )

        self.assertEqual(response.status_code, 200, response.text)
        body = response.json()
        self.assertEqual(body["verdict"], "needs_changes")
        self.assertEqual(body["score"], 0)
        self.assertEqual(body["model"], "offline-structural-only")
        self.assertFalse(body["automated_publication"])
        self.assertIn("بازبینی انسانی", body["summary"])
        broker.assert_not_called()

    def test_offline_mode_file_review_extracts_without_calling_external_models(self):
        with patch.dict(os.environ, {
            "SUPERVISOR_OFFLINE_MODE": "true",
            "CLOUDFLARE_ACCOUNT_ID": "account-test",
            "CLOUDFLARE_API_TOKEN": "token-test",
            "GROQ_API_KEY": "groq-test",
            "GROQ_ZDR_CONFIRMED": "true",
        }, clear=False), patch(
            "file_pipeline.analyze_extracted_content", new_callable=AsyncMock
        ) as text_review, patch(
            "file_pipeline.analyze_image_with_cloudflare", new_callable=AsyncMock
        ) as vision:
            response = self.client.post(
                "/v1/reviews/files",
                headers={"Authorization": "Bearer test-token"},
                data={
                    "product_id": "p-offline-file",
                    "product_title": "سند آفلاین",
                    "product_type": "digital_file",
                    "primary_scan_status": "clean",
                },
                files={"file": ("offline.txt", "متن قابل استخراج".encode(), "text/plain")},
            )

        self.assertEqual(response.status_code, 200, response.text)
        body = response.json()
        self.assertEqual(body["processing_mode"], "offline_structural_only")
        self.assertFalse(body["publication_authorized"])
        self.assertEqual(body["analysis_batch_count"], 0)
        self.assertIn("حالت آفلاین", " ".join(body["warnings"]))
        self.assertIn("متن قابل استخراج", str(body["content_chunks"]))
        text_review.assert_not_awaited()
        vision.assert_not_awaited()

    def test_file_review_provider_forbidden_returns_service_unavailable_for_fallback(self):
        import httpx

        request = httpx.Request("POST", "https://api.cloudflare.com/test")
        response_error = httpx.Response(403, request=request)
        forbidden = httpx.HTTPStatusError("forbidden", request=request, response=response_error)
        with patch.dict(os.environ, {
            "SUPERVISOR_OFFLINE_MODE": "false",
            "GEMINI_API_KEY": "",
            "GROQ_API_KEY": "",
        }, clear=False), patch(
            "main.broker_configured", return_value=True
        ), patch(
            "file_pipeline.analyze_extracted_content", new_callable=AsyncMock, side_effect=forbidden
        ):
            response = self.client.post(
                "/v1/reviews/files",
                headers={"Authorization": "Bearer test-token"},
                data={
                    "product_id": "p-forbidden",
                    "product_title": "سند محدودشده",
                    "product_type": "digital_file",
                    "primary_scan_status": "clean",
                },
                files={"file": ("blocked.txt", "متن آزمایشی".encode(), "text/plain")},
            )

        self.assertEqual(response.status_code, 503, response.text)

if __name__ == "__main__":
    unittest.main()
