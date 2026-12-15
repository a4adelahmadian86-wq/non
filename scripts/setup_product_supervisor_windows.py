from __future__ import annotations

import json
import os
import secrets
import shutil
import subprocess
import sys
import time
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.parse import urlsplit, urlunsplit
from urllib.request import HTTPRedirectHandler, ProxyHandler, Request, build_opener

ROOT = Path(__file__).resolve().parents[1]
WORKER = ROOT / "services" / "product-supervisor"
LARAVEL_ENV = ROOT / ".env"
MIGRATIONS = [
    "database/migrations/2026_09_29_000004_seed_rbac_defaults.php",
    "database/migrations/2026_12_12_000001_create_storage_volume_usage_monthly_table.php",
    "database/migrations/2026_12_12_000002_add_reserved_download_bytes_to_storage_volume_usage_monthly.php",
    "database/migrations/2026_12_12_000001_set_conservative_arvan_knowledge_capacity.php",
    "database/migrations/2026_12_12_000003_create_product_ai_provider_pools.php",
    "database/migrations/2026_12_12_000004_add_tokens_per_minute_to_ai_provider_accounts.php",
    "database/migrations/2026_12_12_000005_enforce_free_ai_provider_quota_ceilings.php",
]
SERVICE_URL = "http://127.0.0.1:8091"


class RejectRedirects(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def local_http_opener():
    # The broker token and local health probes must never pass through an
    # environment-configured HTTP proxy or follow a redirect off loopback.
    return build_opener(ProxyHandler({}), RejectRedirects())


def parse_env(path: Path) -> tuple[list[str], dict[str, str]]:
    if not path.is_file():
        raise RuntimeError(f"فایل .env لاراول پیدا نشد: {path}")
    lines = path.read_text(encoding="utf-8-sig").splitlines()
    values: dict[str, str] = {}
    for line in lines:
        stripped = line.strip()
        if not stripped or stripped.startswith("#") or "=" not in line:
            continue
        key, value = line.split("=", 1)
        value = value.strip()
        if len(value) >= 2 and value[0] == value[-1] and value[0] in {"'", '"'}:
            value = value[1:-1]
        values[key.strip()] = value
    return lines, values


def write_env(path: Path, lines: list[str], updates: dict[str, str]) -> None:
    output: list[str] = []
    written: set[str] = set()
    for line in lines:
        if "=" in line and not line.lstrip().startswith("#"):
            key = line.split("=", 1)[0].strip()
            if key in updates:
                if key not in written:
                    output.append(f"{key}={updates[key]}")
                    written.add(key)
                continue
        output.append(line)
    for key, value in updates.items():
        if key not in written:
            output.append(f"{key}={value}")
    path.write_text("\n".join(output) + "\n", encoding="utf-8")


def local_app_base(app_url: str) -> str:
    parsed = urlsplit(app_url.strip())
    host = (parsed.hostname or "").lower()
    if parsed.scheme != "http" or host not in {"127.0.0.1", "localhost", "::1"}:
        raise RuntimeError(
            "APP_URL در .env باید برای راه‌اندازی محلی به http://127.0.0.1 یا http://localhost اشاره کند. "
            "تنظیمات عمومی را خودکار تغییر نمی‌دهم."
        )
    if parsed.username or parsed.password or parsed.query or parsed.fragment:
        raise RuntimeError("APP_URL دارای اجزای غیرمنتظره است؛ تنظیمات تغییر نکرد.")
    netloc = parsed.netloc
    return urlunsplit(("http", netloc, "", "", "")).rstrip("/")


def ai_capability_readiness(payload: dict[str, object]) -> dict[str, bool]:
    """Only verified broker capacity counts as AI readiness; a reachable broker alone is insufficient."""
    return {
        "file_text": payload.get("ready_for_file_text") is True,
        "vision": payload.get("ready_for_vision") is True,
        "audio": payload.get("ready_for_audio") is True,
    }


def verify_local_broker(base_url: str, token: str) -> dict[str, object]:
    url = base_url.rstrip("/") + "/api/internal/product-ai/status"
    request = Request(
        url,
        headers={"Authorization": f"Bearer {token}", "Accept": "application/json"},
        method="GET",
    )
    try:
        with local_http_opener().open(request, timeout=8) as response:
            if response.status != 200:
                raise RuntimeError(f"پاسخ مسیر داخلی Laravel نامعتبر بود: HTTP {response.status}")
            payload = json.load(response)
            if (
                not isinstance(payload, dict)
                or payload.get("configured") is not True
                or not isinstance(payload.get("account_count"), int)
                or not isinstance(payload.get("ready_for_text"), bool)
                or not isinstance(payload.get("ready_for_file_text"), bool)
                or not isinstance(payload.get("ready_for_vision"), bool)
                or not isinstance(payload.get("ready_for_audio"), bool)
                or not isinstance(payload.get("ready_for_product_metadata"), bool)
            ):
                raise RuntimeError("پاسخ مسیر داخلی Laravel قالب سلامت Product AI مورد انتظار را ندارد.")
            return payload
    except HTTPError as exception:
        raise RuntimeError(
            f"مسیر داخلی Product AI در APP_URL پاسخ HTTP {exception.code} داد؛ نشانی محلی و تنظیمات Laravel را بررسی کن."
        ) from exception
    except (URLError, TimeoutError, OSError, ValueError) as exception:
        raise RuntimeError(
            "اتصال به مسیر داخلی Product AI برقرار نشد؛ XAMPP و APP_URL محلی را بررسی کن."
        ) from exception


def run_supervisor(
    venv_python: Path,
    environment: dict[str, str],
    php: str,
    queue_connection: str,
    require_ai: bool = False,
) -> int:
    command = [
        str(venv_python), "-m", "uvicorn", "main:app",
        "--host", "127.0.0.1", "--port", "8091", "--workers", "1",
        "--limit-concurrency", "2", "--timeout-keep-alive", "5",
    ]
    process = subprocess.Popen(command, cwd=WORKER, env=environment)
    queue_worker = None

    def stop_process(child: subprocess.Popen | None) -> None:
        if child is None or child.poll() is not None:
            return
        child.terminate()
        try:
            child.wait(timeout=8)
        except subprocess.TimeoutExpired:
            child.kill()
            child.wait()

    def start_queue_worker() -> subprocess.Popen:
        worker_command = [
            php, "artisan", "queue:work",
            "--queue=documents",
            "--sleep=3", "--timeout=900", "--tries=3",
            "--max-time=900", "--memory=256",
        ]
        return subprocess.Popen(
            worker_command,
            cwd=ROOT,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )

    try:
        # Broker status may take up to eight seconds while Laravel checks
        # account quotas; allow that request to finish instead of timing out
        # a healthy service during first startup.
        deadline = time.monotonic() + 60
        opener = local_http_opener()
        while time.monotonic() < deadline:
            return_code = process.poll()
            if return_code is not None:
                raise RuntimeError(f"سرویس ناظر پیش از تأیید سلامت متوقف شد (exit={return_code}).")
            try:
                request = Request("http://127.0.0.1:8091/health", headers={"Accept": "application/json"})
                with opener.open(request, timeout=12) as response:
                    payload = json.load(response)
                    if (
                        response.status == 200
                        and isinstance(payload, dict)
                        and payload.get("status") == "ok"
                        and payload.get("service") == "product-supervisor"
                    ):
                        readiness_request = Request(
                            "http://127.0.0.1:8091/v1/ready",
                            headers={
                                "Accept": "application/json",
                                "Authorization": "Bearer " + environment["SUPERVISOR_API_TOKEN"],
                            },
                        )
                        with opener.open(readiness_request, timeout=12) as readiness_response:
                            readiness = json.load(readiness_response)
                        broker = (readiness.get("providers") or {}).get("product_ai_broker") or {}
                        ai_capacity_ready = (
                            broker.get("ready_for_file_text") is True
                            and broker.get("ready_for_vision") is True
                        )
                        if (
                            readiness_response.status == 200
                            and readiness.get("authenticated") is True
                            and broker.get("configured") is True
                            and (not require_ai or ai_capacity_ready)
                        ):
                            if require_ai:
                                print("سلامت سرویس ناظر، احراز هویت داخلی و ظرفیت واقعی AI متن/تصویر تأیید شد.")
                            else:
                                print("سلامت سرویس ناظر و احراز هویت داخلی تأیید شد؛ سرویس عمداً در حالت ساختاری/آفلاین است.")
                            break
            except (HTTPError, URLError, TimeoutError, OSError, ValueError):
                time.sleep(0.5)
        else:
            raise RuntimeError("سرویس ناظر در مهلت مقرر به وضعیت سالم نرسید؛ پنجرهٔ خطا را باز نگه دار.")

        if queue_connection == "database":
            queue_worker = start_queue_worker()
            print("کارگر صف اختصاصی اسناد و تحلیل محصول فعال شد.")
        elif queue_connection == "sync":
            print("صف Laravel روی sync است؛ کارگر جداگانه لازم نیست.")
        else:
            raise RuntimeError(
                "QUEUE_CONNECTION باید database یا sync باشد تا راه‌اندازی محلی بدون سرویس صف اضافی انجام شود."
            )

        # Do not run Laravel's full scheduler in this local helper: it could
        # trigger unrelated site tasks. Poll only the AI-document recovery command.
        next_recovery_check = time.monotonic() + 60
        print("بازیابی خودکار اسناد نیمه‌کامل هر ۳۰ دقیقه بررسی می‌شود؛ زمان‌بندی سایر بخش‌های سایت اجرا نمی‌شود.")
        while process.poll() is None:
            if queue_worker is not None and queue_worker.poll() is not None:
                if queue_worker.returncode != 0:
                    raise RuntimeError(
                        f"کارگر صف اسناد با کد {queue_worker.returncode} متوقف شد؛ اتصال پایگاه داده، جدول jobs و storage/logs/laravel.log را بررسی کن."
                    )
                queue_worker = start_queue_worker()
                print("کارگر صف پس از چرخهٔ نگهداری خودکار دوباره راه‌اندازی شد.")
            if time.monotonic() >= next_recovery_check:
                try:
                    recovery = subprocess.run(
                        [php, "artisan", "farast:retry-offline-product-documents", "--limit=25"],
                        cwd=ROOT,
                        stdout=subprocess.PIPE,
                        stderr=subprocess.PIPE,
                        text=True,
                        encoding="utf-8",
                        errors="replace",
                        timeout=900,
                        check=False,
                    )
                    if recovery.stdout.strip():
                        print(recovery.stdout.strip())
                    if recovery.returncode != 0:
                        print("بررسی بازیابی اسناد ناموفق بود؛ در چرخهٔ بعدی دوباره تلاش می‌شود.")
                except subprocess.TimeoutExpired:
                    print("بررسی بازیابی اسناد بیش از حد طول کشید؛ در چرخهٔ بعدی دوباره تلاش می‌شود.")
                next_recovery_check = time.monotonic() + 1800
            time.sleep(1)

        return_code = process.returncode
        if return_code != 0:
            raise RuntimeError(f"سرویس ناظر با کد {return_code} متوقف شد.")
        return return_code
    except KeyboardInterrupt:
        stop_process(process)
        raise
    except Exception:
        stop_process(process)
        raise
    finally:
        stop_process(queue_worker)


def find_php() -> str:
    xampp = Path(r"C:\xampp\php\php.exe")
    if xampp.is_file():
        return str(xampp)
    found = shutil.which("php")
    if found:
        return found
    raise RuntimeError("PHP پیدا نشد. XAMPP را نصب/اجرا کن یا PHP را به PATH ویندوز اضافه کن.")


def main() -> int:
    if sys.version_info[:2] != (3, 12):
        raise RuntimeError("این سرویس با Python 3.12.11 تنظیم شده است. فایل CMD را با Python 3.12 اجرا کن.")
    if not (WORKER / "requirements.txt").is_file():
        raise RuntimeError("پوشه services/product-supervisor یا requirements.txt پیدا نشد.")

    lines, current = parse_env(LARAVEL_ENV)
    if not current.get("APP_KEY", "").strip():
        raise RuntimeError("APP_KEY در .env خالی است؛ ابتدا پیکربندی معمول Laravel را کامل کن.")

    base_url = local_app_base(current.get("APP_URL", ""))
    existing_url = current.get("FARAST_PRODUCT_SUPERVISOR_URL", "").strip().rstrip("/")
    if existing_url and existing_url not in {SERVICE_URL, "http://localhost:8091"}:
        raise RuntimeError(
            "FARAST_PRODUCT_SUPERVISOR_URL از قبل به نشانی دیگری اشاره می‌کند. "
            "برای جلوگیری از جایگزینی تنظیمات موجود، راه‌اندازی متوقف شد."
        )

    local_data = Path(os.environ.get("LOCALAPPDATA", str(Path.home() / "AppData" / "Local")))
    secret_dir = local_data / "FARAST"
    secret_dir.mkdir(parents=True, exist_ok=True)
    worker_env_path = secret_dir / "product-supervisor.env"
    _, saved_worker = parse_env(worker_env_path) if worker_env_path.exists() else ([], {})

    broker_token = (
        current.get("PRODUCT_AI_BROKER_TOKEN", "").strip()
        or saved_worker.get("PRODUCT_AI_BROKER_TOKEN", "").strip()
        or secrets.token_urlsafe(48)
    )
    supervisor_token = (
        current.get("FARAST_PRODUCT_SUPERVISOR_TOKEN", "").strip()
        or saved_worker.get("SUPERVISOR_API_TOKEN", "").strip()
        or secrets.token_urlsafe(48)
    )

    write_env(
        LARAVEL_ENV,
        lines,
        {
            "PRODUCT_AI_BROKER_TOKEN": broker_token,
            "FARAST_PRODUCT_SUPERVISOR_URL": SERVICE_URL,
            "FARAST_PRODUCT_SUPERVISOR_TOKEN": supervisor_token,
            "FARAST_PRODUCT_SUPERVISOR_LOCAL_ONLY": "true",
        },
    )
    php = find_php()
    print("۱/۸ بررسی پیکربندی Laravel انجام شد؛ هیچ کلید ارائه‌دهنده‌ای دریافت یا چاپ نشد.")
    subprocess.run([php, "artisan", "config:clear"], cwd=ROOT, check=True)
    subprocess.run([php, "artisan", "route:clear"], cwd=ROOT, check=True)
    print("۲/۸ آماده‌سازی مجوز مدیریت AI و جداول حساب‌های موتور...")
    for migration in MIGRATIONS:
        subprocess.run(
            [php, "artisan", "migrate", "--path=" + migration, "--force"],
            cwd=ROOT,
            check=True,
        )
    print("۳/۸ تأیید اتصال و موجودی باکت آروان؛ فقط درخواست‌های خواندنی S3 و metrics...")
    subprocess.run([php, "artisan", "storage:verify-arvan-knowledge-volume"], cwd=ROOT, check=True)
    print("۴/۸ بررسی و آماده‌سازی کلید مستقل رمزنگاری پایگاه دانش...")
    subprocess.run([php, "artisan", "farast:configure-knowledge-encryption-key"], cwd=ROOT, check=True)
    print("۵/۸ آزمون واقعی نوشتن، خواندن، رمزگشایی، checksum و حذف در باکت خصوصی Arvan...")
    subprocess.run([php, "artisan", "farast:verify-knowledge-storage-roundtrip"], cwd=ROOT, check=True)
    print("۶/۸ بررسی واقعی آمادگی موتورهای هوش مصنوعی...")
    broker_readiness = verify_local_broker(base_url, broker_token)
    capabilities = ai_capability_readiness(broker_readiness)
    ai_ready = capabilities["file_text"] and capabilities["vision"]
    offline_mode = not ai_ready

    write_env(
        worker_env_path,
        [],
        {
            "SUPERVISOR_API_TOKEN": supervisor_token,
            "SUPERVISOR_OFFLINE_MODE": "true" if offline_mode else "false",
            "PRODUCT_AI_BROKER_URL": base_url + "/api/internal/product-ai",
            "PRODUCT_AI_BROKER_ALLOWED_HOSTS": "",
            "PRODUCT_AI_BROKER_TOKEN": broker_token,
        },
    )
    if ai_ready:
        print("آمادگی واقعی AI برای متن و تصویر تأیید شد؛ پردازش معنایی فعال می‌شود.")
    else:
        missing = []
        if not capabilities["file_text"]:
            missing.append("تحلیل متن فایل")
        if not capabilities["vision"]:
            missing.append("تحلیل تصویر")
        print("هشدار: اتصال broker برقرار است اما ظرفیت AI کامل نیست: " + "، ".join(missing))
        print("سرویس فقط در حالت ساختاری/آفلاین اجرا می‌شود؛ هیچ بررسی هوشمند کامل یا تأیید AI گزارش نخواهد شد.")
    if not capabilities["audio"]:
        print("قابلیت صوت هنوز آماده نیست؛ فایل‌های دارای صوت تا افزودن حساب مجاز در صف/وضعیت قابل‌بازیابی می‌مانند.")

    venv = WORKER / ".venv-farast312"
    venv_python = venv / "Scripts" / "python.exe"
    if not venv_python.is_file():
        print("۷/۸ ساخت محیط Python 3.12...")
        subprocess.run([sys.executable, "-m", "venv", str(venv)], cwd=WORKER, check=True)
    print("۷/۸ بررسی و نصب وابستگی‌های قفل‌شده...")
    subprocess.run(
        [str(venv_python), "-m", "pip", "install", "--disable-pip-version-check", "-r", "requirements.txt"],
        cwd=WORKER,
        check=True,
    )

    worker_values = {
        "SUPERVISOR_API_TOKEN": supervisor_token,
        "SUPERVISOR_OFFLINE_MODE": "true" if offline_mode else "false",
        "PRODUCT_AI_BROKER_URL": base_url + "/api/internal/product-ai",
        "PRODUCT_AI_BROKER_ALLOWED_HOSTS": "",
        "PRODUCT_AI_BROKER_TOKEN": broker_token,
    }
    environment = os.environ.copy()
    environment.update(worker_values)
    print("۸/۸ سرویس ناظر محلی روی http://127.0.0.1:8091 اجرا می‌شود.")
    print("این پنجره را تا پایان استفاده از سایت باز نگه دار. برای توقف Ctrl+C را بزن.")
    queue_connection = current.get("QUEUE_CONNECTION", "database").strip().lower() or "database"
    run_supervisor(venv_python, environment, php, queue_connection, require_ai=ai_ready)
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except KeyboardInterrupt:
        print("\nسرویس ناظر متوقف شد.")
        raise SystemExit(0)
    except Exception as exc:
        print(f"\nخطا: {exc}")
        raise SystemExit(1)
