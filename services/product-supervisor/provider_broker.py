"""Private, quota-aware provider account broker client for Product Supervisor."""
from __future__ import annotations

import os
import re
import ipaddress
from urllib.parse import urlsplit
from typing import Any

import httpx


def _broker_url_is_safe(value: str) -> bool:
    try:
        parsed = urlsplit(value.strip())
        if parsed.username or parsed.password or parsed.query or parsed.fragment:
            return False
        if not parsed.hostname or parsed.path.rstrip("/") != "/api/internal/product-ai":
            return False
        host = parsed.hostname.lower().rstrip(".")
        if host in {"metadata", "metadata.google.internal", "metadata.azure.internal", "instance-data"} or host.startswith("metadata."):
            return False
        local_host = host == "localhost" or host.endswith((".internal", ".local", ".svc", ".cluster.local", ".test"))
        if local_host:
            return parsed.scheme == "http"

        try:
            address = ipaddress.ip_address(host)
        except ValueError:
            address = None

        if parsed.scheme == "https":
            allowed_hosts = {
                item.strip().lower().rstrip(".")
                for item in os.getenv("PRODUCT_AI_BROKER_ALLOWED_HOSTS", "").split(",")
                if item.strip()
            }
            return address is None and "." in host and host in allowed_hosts and parsed.port in (None, 443)
        if parsed.scheme != "http" or address is None:
            return False
        if isinstance(address, ipaddress.IPv4Address):
            return any(address in ipaddress.ip_network(network) for network in (
                "10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16", "127.0.0.0/8",
            ))
        return address == ipaddress.ip_address("::1") or address in ipaddress.ip_network("fc00::/7")
    except (ValueError, TypeError):
        return False


def broker_configured() -> bool:
    url = os.getenv("PRODUCT_AI_BROKER_URL", "").strip()
    token = os.getenv("PRODUCT_AI_BROKER_TOKEN", "").strip()
    return bool(url and token and _broker_url_is_safe(url))


def _base_url() -> str:
    return os.getenv("PRODUCT_AI_BROKER_URL", "").strip().rstrip("/")


def _headers() -> dict[str, str]:
    token = os.getenv("PRODUCT_AI_BROKER_TOKEN", "").strip()
    if not token:
        raise RuntimeError("product_ai_broker_not_configured")
    return {"Authorization": f"Bearer {token}", "Accept": "application/json"}


async def lease(
    capability: str,
    estimated_tokens: int = 0,
    estimated_provider_units: int = 0,
    purpose: str = "file_analysis",
) -> dict[str, Any]:
    if not broker_configured():
        raise RuntimeError("product_ai_broker_not_configured")
    timeout = httpx.Timeout(12, connect=5)
    async with httpx.AsyncClient(timeout=timeout, follow_redirects=False, trust_env=False) as client:
        response = await client.post(
            f"{_base_url()}/lease",
            headers=_headers(),
            json={
                "capability": capability,
                "estimated_tokens": max(0, estimated_tokens),
                "estimated_provider_units": max(0, estimated_provider_units),
                "purpose": purpose,
            },
        )
        response.raise_for_status()
        payload = response.json()

    required = {"request_id", "provider", "api_key", "model", "capability"}
    if not isinstance(payload, dict) or not required.issubset(payload):
        raise RuntimeError("invalid_product_ai_lease")
    if payload["provider"] not in {"cloudflare", "groq", "gemini"}:
        raise RuntimeError("unsupported_product_ai_provider")
    if not isinstance(payload["api_key"], str) or not payload["api_key"]:
        raise RuntimeError("empty_product_ai_credential")
    return payload


async def report(
    account_lease: dict[str, Any],
    *,
    success: bool,
    http_status: int = 0,
    input_tokens: int = 0,
    output_tokens: int = 0,
    latency_ms: int = 0,
    retry_after_seconds: int = 0,
    error_code: str = "",
    rate_limits: dict[str, int] | None = None,
) -> None:
    if not broker_configured():
        return
    payload = {
        "request_id": str(account_lease.get("request_id") or ""),
        "success": bool(success),
        "http_status": max(0, min(599, int(http_status))),
        "input_tokens": max(0, int(input_tokens)),
        "output_tokens": max(0, int(output_tokens)),
        "latency_ms": max(0, int(latency_ms)),
        "retry_after_seconds": max(0, min(3600, int(retry_after_seconds))),
        "error_code": "".join(ch for ch in str(error_code).lower() if ch.isalnum() or ch in "_:-")[:80],
        "rate_limits": {
            key: max(0, int(value))
            for key, value in (rate_limits or {}).items()
            if key in {"requests_limit", "requests_remaining", "tokens_limit", "tokens_remaining", "reset_seconds"}
        },
    }
    try:
        timeout = httpx.Timeout(8, connect=3)
        async with httpx.AsyncClient(timeout=timeout, follow_redirects=False, trust_env=False) as client:
            response = await client.post(
                f"{_base_url()}/report",
                headers=_headers(),
                json=payload,
            )
            response.raise_for_status()
    except httpx.HTTPError:
        # Never log secrets, prompts, model output or broker response bodies.
        return


def chat_endpoint(account_lease: dict[str, Any]) -> tuple[str, dict[str, str], str]:
    provider = str(account_lease.get("provider") or "")
    model = str(account_lease.get("model") or "")
    key = str(account_lease.get("api_key") or "")
    if provider == "cloudflare":
        account_id = str(account_lease.get("account_identifier") or "")
        if not account_id or not model.startswith("@"):
            raise RuntimeError("invalid_cloudflare_account_lease")
        url = (
            f"https://api.cloudflare.com/client/v4/accounts/{account_id}"
            "/ai/v1/chat/completions"
        )
        headers = {
            "Authorization": f"Bearer {key}",
            "Accept": "application/json",
            "Content-Type": "application/json",
        }
        return url, headers, model
    if provider == "groq":
        return (
            "https://api.groq.com/openai/v1/chat/completions",
            {"Authorization": f"Bearer {key}", "Accept": "application/json", "Content-Type": "application/json"},
            model,
        )
    raise RuntimeError("provider_does_not_support_openai_chat")


async def status() -> dict[str, Any]:
    if not broker_configured():
        return {"configured": False, "ready_for_text": False, "ready_for_vision": False, "ready_for_audio": False}
    try:
        timeout = httpx.Timeout(8, connect=3)
        async with httpx.AsyncClient(timeout=timeout, follow_redirects=False, trust_env=False) as client:
            response = await client.get(f"{_base_url()}/status", headers=_headers())
            response.raise_for_status()
            payload = response.json()
        return payload if isinstance(payload, dict) else {"configured": True}
    except httpx.HTTPError:
        return {"configured": True, "reachable": False, "ready_for_text": False, "ready_for_vision": False, "ready_for_audio": False}


def is_cloudflare_daily_quota_error(account_lease: dict[str, Any] | None, response: httpx.Response) -> bool:
    if not account_lease or account_lease.get("provider") != "cloudflare" or response.status_code not in {400, 429}:
        return False
    try:
        body = response.json()
        safe_text = str(body).lower()
    except (ValueError, TypeError):
        safe_text = ""
    return any(marker in safe_text for marker in ("neuron", "daily quota", "daily limit", "quota exceeded", "limit exceeded"))


def rate_limit_snapshot(headers: Any) -> dict[str, int]:
    """Capture only numeric rate-limit metadata; never persist arbitrary response headers."""
    source = {str(key).lower(): str(value).strip() for key, value in dict(headers or {}).items()}
    result: dict[str, int] = {}
    mapping = {
        "x-ratelimit-limit-requests": "requests_limit",
        "x-ratelimit-remaining-requests": "requests_remaining",
        "x-ratelimit-limit-tokens": "tokens_limit",
        "x-ratelimit-remaining-tokens": "tokens_remaining",
    }
    for header, field in mapping.items():
        value = source.get(header, "")
        if value.isdigit():
            result[field] = max(0, int(value))
    reset_values = []
    if result.get("requests_remaining") == 0:
        reset_values.append(source.get("x-ratelimit-reset-requests", ""))
    if result.get("tokens_remaining") == 0:
        reset_values.append(source.get("x-ratelimit-reset-tokens", ""))
    reset_values.append(source.get("retry-after", ""))
    for reset in reset_values:
        if not reset:
            continue
        try:
            seconds = int(float(reset))
        except ValueError:
            seconds = 0
            total = 0.0
            for amount, unit in re.findall(r"(\d+(?:\.\d+)?)(ms|s|m|h|d)", reset.lower()):
                factor = {"ms": 0.001, "s": 1, "m": 60, "h": 3600, "d": 86400}[unit]
                total += float(amount) * factor
            if total > 0:
                seconds = int(total + 0.999)
        if seconds > 0:
            result["reset_seconds"] = max(result.get("reset_seconds", 0), min(86400, seconds))
    return result


def extract_usage(provider: str, envelope: dict[str, Any]) -> tuple[int, int]:
    if provider == "gemini":
        usage = envelope.get("usageMetadata") or {}
        return max(0, int(usage.get("promptTokenCount") or 0)), max(0, int(usage.get("candidatesTokenCount") or 0))
    usage = envelope.get("usage") or {}
    return max(0, int(usage.get("prompt_tokens") or 0)), max(0, int(usage.get("completion_tokens") or 0))
