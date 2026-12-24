# GPT-6.3 Astra در مسیرهای فعلی هوش مصنوعی

سایت بدون افزودن بخش یا ارائه‌دهندهٔ جدیدی در پنل، با مدل `gpt-6.3-astra` (OpenAI) کار می‌کند.

## تنظیم

فقط در محیط استقرار:

```
OPENAI_API_KEY=...
OPENAI_MODEL=gpt-6.3-astra
```

`OPENAI_BASE_URL` اختیاری است (پیش‌فرض `https://api.openai.com/v1`).

اگر نام مدل در فیلدهای فعلی سایت (مدل گفت‌وگوی دستیار یا مدل Gemini) به شکل یک مدل OpenAI
(`gpt-6...`، `gpt-5...`، `o1`/`o3`/`o4`) ثبت شده باشد، همان نام به‌عنوان مدل استفاده می‌شود.

## مسیرها

- `App\Services\AI\OpenAiService` — کلاینت Responses API (`POST /v1/responses`)؛ مدل `gpt-6.3-astra`
  فقط از طریق Responses API مستند شده است (Chat Completions ندارد). تلاش استدلالی برای مدل‌های
  استدلالی با `reasoning.effort=low` ارسال می‌شود.
- دستیار سایت (`GlobalAssistantController::chatStream` و `chat`): وقتی کلید ثبت شده باشد، اول
  OpenAI را امتحان می‌کند؛ خطای آن به درگاه فعلی (gateway/fallback) و سپس Groq برمی‌گردد.
- ویرایشگر (`GeminiEditorProvider`): خروجی ساخت‌یافته با `text.format` نوع `json_schema` از
  OpenAI گرفته می‌شود؛ در خطا همان زنجیرهٔ gateway → Gemini فعال است.
- حالت `FARAST_VOICE_LOCAL_SPEECH_ENABLED`/`services.voice.local_only`: هیچ مسیر ابری از جمله
  OpenAI فراخوانی نمی‌شود.

## تست

`tests/Feature/OpenAiAstraIntegrationTest.php` — مسیر دستیار (عادی و جریانی)، ویرایشگر با JSON
Schema، اولویت مدل ثبت‌شده در فیلد سایت، بازگشت به درگاه در خطای OpenAI و غیرفعال‌بودن در حالت local-only.
