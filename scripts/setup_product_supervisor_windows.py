from __future__ import annotations

import os
import secrets
import shutil
import subprocess
import sys
from pathlib import Path
from urllib.parse import urlsplit, urlunsplit

ROOT = Path(__file__).resolve().parents[1]
WORKER = ROOT / "services" / "product-supervisor"
LARAVEL_ENV = ROOT / ".env"
MIGRATIONS = [
    "database/migrations/2026_09_29_000004_seed_rbac_defaults.php",
    "database/migrations/2026_12_12_000001_create_storage_volume_usage_monthly_table.php",
    "database/migrations/2026_12_12_000002_add_reserved_download_bytes_to_storage_volume_usage_monthly.php",
    "database/migrations/2026_12_12_000003_create_product_ai_provider_pools.php",
    "database/migrations/2026_12_12_000004_add_tokens_per_minute_to_ai_provider_accounts.php",
]
SERVICE_URL = "http://127.0.0.1:8091"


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
    write_env(
        worker_env_path,
        [],
        {
            "SUPERVISOR_API_TOKEN": supervisor_token,
            "SUPERVISOR_OFFLINE_MODE": "false",
            "PRODUCT_AI_BROKER_URL": base_url + "/api/internal/product-ai",
            "PRODUCT_AI_BROKER_ALLOWED_HOSTS": "",
            "PRODUCT_AI_BROKER_TOKEN": broker_token,
        },
    )

    php = find_php()
    print("۱/۶ بررسی پیکربندی Laravel انجام شد؛ هیچ کلید ارائه‌دهنده‌ای دریافت یا چاپ نشد.")
    subprocess.run([php, "artisan", "config:clear"], cwd=ROOT, check=True)
    print("۲/۶ آماده‌سازی مجوز مدیریت AI و جداول حساب‌های موتور...")
    for migration in MIGRATIONS:
        subprocess.run(
            [php, "artisan", "migrate", "--path=" + migration, "--force"],
            cwd=ROOT,
            check=True,
        )
    print("۳/۶ بررسی و آماده‌سازی کلید مستقل رمزنگاری پایگاه دانش...")
    subprocess.run([php, "artisan", "farast:configure-knowledge-encryption-key"], cwd=ROOT, check=True)
    print("۴/۶ آزمون واقعی نوشتن، خواندن، رمزگشایی، checksum و حذف در باکت خصوصی Arvan...")
    subprocess.run([php, "artisan", "farast:verify-knowledge-storage-roundtrip"], cwd=ROOT, check=True)

    venv = WORKER / ".venv-farast312"
    venv_python = venv / "Scripts" / "python.exe"
    if not venv_python.is_file():
        print("۵/۶ ساخت محیط Python 3.12...")
        subprocess.run([sys.executable, "-m", "venv", str(venv)], cwd=WORKER, check=True)
    print("۵/۶ بررسی و نصب وابستگی‌های قفل‌شده...")
    subprocess.run(
        [str(venv_python), "-m", "pip", "install", "--disable-pip-version-check", "-r", "requirements.txt"],
        cwd=WORKER,
        check=True,
    )

    worker_values = {
        "SUPERVISOR_API_TOKEN": supervisor_token,
        "SUPERVISOR_OFFLINE_MODE": "false",
        "PRODUCT_AI_BROKER_URL": base_url + "/api/internal/product-ai",
        "PRODUCT_AI_BROKER_ALLOWED_HOSTS": "",
        "PRODUCT_AI_BROKER_TOKEN": broker_token,
    }
    environment = os.environ.copy()
    environment.update(worker_values)
    print("۶/۶ سرویس ناظر محلی روی http://127.0.0.1:8091 اجرا می‌شود.")
    print("این پنجره را تا پایان استفاده از سایت باز نگه دار. برای توقف Ctrl+C را بزن.")
    subprocess.run(
        [
            str(venv_python), "-m", "uvicorn", "main:app",
            "--host", "127.0.0.1", "--port", "8091", "--workers", "1",
            "--limit-concurrency", "2", "--timeout-keep-alive", "5",
        ],
        cwd=WORKER,
        env=environment,
        check=True,
    )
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
