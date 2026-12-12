<div data-product-intake
    data-embedded="1"
    data-session-id=""
    data-product-type="{{ $product->type }}"
    data-start-url="{{ route('admin.store.intakes.start') }}"
    data-submit-url-template="{{ route('admin.store.intakes.submit', '__SESSION__') }}"
    data-progress-url-template="{{ route('admin.store.intakes.progress', '__SESSION__') }}"
    data-preflight-url-template="{{ route('admin.store.intakes.files.preflight', ['session' => '__SESSION__']) }}"
    data-confirm-url-template="{{ route('admin.store.intakes.files.confirm', ['session' => '__SESSION__', 'ingestionId' => '__INGESTION__']) }}"
    data-cancel-url-template="{{ route('admin.store.intakes.files.cancel', ['session' => '__SESSION__', 'ingestionId' => '__INGESTION__']) }}"
    data-retry-url-template="{{ route('admin.store.intakes.files.retry-review', ['session' => '__SESSION__', 'ingestionId' => '__INGESTION__']) }}">
    <div class="intake-drop-overlay" data-intake-drop-overlay hidden aria-hidden="true">
        <div><strong>فایل یا پوشه را اینجا رها کنید</strong><span>فایل‌ها به فهرست انتخاب‌شده اضافه می‌شوند.</span></div>
    </div>
    <p class="product-ingestion-info" data-intake-message role="status" aria-live="polite">پس از تکمیل مشخصات، نشست امن بارگذاری ایجاد می‌شود.</p>
    <section class="store-panel" data-intake-upload hidden>
        <div class="product-editor-heading">
            <div><span>بارگذاری خصوصی</span><h3>انتخاب فایل یا پوشه</h3></div>
            <span class="product-editor-step" data-intake-type-label></span>
        </div>
        <p>فایل‌ها ابتدا فقط در قرنطینه خصوصی ذخیره و بررسی ساختاری می‌شوند. تا تأیید گزارش هر فایل، به فضای نهایی منتقل نخواهند شد.</p>
        <div class="product-editor-grid">
            <label class="product-field product-field-wide">
                انتخاب چند فایل
                <input type="file" multiple data-intake-file-picker accept=".pdf,.zip,.tar,.gz,.bz2,.docx,.xlsx,.pptx,.txt,.csv,.md,.jpg,.jpeg,.png,.webp,.gif,.mp3,.wav,.ogg,.flac,.m4a,.mp4,.webm,.mov">
            </label>
            <label class="product-field product-field-wide">
                انتخاب پوشه
                <input type="file" multiple webkitdirectory directory data-intake-folder-picker>
                <small>ساختار پوشه برای نمایش و گزارش‌گیری حفظ می‌شود؛ مسیر محلی دستگاه در سرور ذخیره نمی‌شود.</small>
            </label>
        </div>
        <div class="product-ingestion-report-grid" data-intake-stats>
            <div><small>تعداد فایل</small><b data-stat-files>۰</b></div>
            <div><small>تعداد پوشه</small><b data-stat-folders>۰</b></div>
            <div><small>فایل آرشیو</small><b data-stat-archives>۰</b></div>
            <div><small>حجم کل</small><b data-stat-size>۰ بایت</b></div>
        </div>
        <div class="product-ingestion-queue" data-intake-file-list></div>
        <div class="product-ingestion-actions">
            <button type="button" class="store-primary-btn" data-intake-process disabled>بررسی و انتقال فایل‌ها به قرنطینه</button>
            <button type="button" class="store-outline-btn" data-intake-clear>پاک‌کردن انتخاب‌ها</button>
        </div>
    </section>

    <section class="store-panel" data-intake-review hidden>
        <div class="product-editor-heading">
            <div><span>کنترل فایل</span><h3>وضعیت بررسی و تأیید</h3></div>
            <span class="product-editor-step" data-intake-session-status>در انتظار</span>
        </div>
        <div class="product-ingestion-report-grid">
            <div><small>فایل‌های ذخیره‌شده</small><b data-progress-uploaded>۰</b></div>
            <div><small>بررسی تکمیل‌شده</small><b data-progress-reviewed>۰</b></div>
            <div><small>در انتظار بررسی</small><b data-progress-pending>۰</b></div>
            <div><small>نیازمند رسیدگی</small><b data-progress-attention>۰</b></div>
        </div>
        <div class="product-ingestion-queue" data-intake-review-list></div>
        <div class="store-alert error" data-intake-attention hidden>برخی فایل‌ها هنوز بررسی کامل و قابل تأیید ندارند. تا رفع وضعیت آن‌ها امکان ادامه وجود ندارد.</div>
    </section>

    <section class="store-panel" data-intake-next hidden>
        <div class="product-editor-heading">
            <div><span>مرحله فایل تکمیل شد</span><h3>فایل‌ها آماده‌اند</h3></div>
            <span class="product-editor-step">بازبینی کامل شد</span>
        </div>
        <p>همه فایل‌ها در قرنطینه خصوصی بررسی و به فضای مدیریت‌شده منتقل شده‌اند. اکنون با دکمه «مرحله بعد» به تنظیم نمایش محصول بروید.</p>
        <p class="product-ingestion-info" data-intake-editor-status role="status" aria-live="polite"></p>
    </section>
</div>

<div class="product-ai-content-modal" data-intake-file-modal hidden>
    <div class="product-ai-content-dialog" role="dialog" aria-modal="true" aria-labelledby="intake-file-title">
        <div class="product-ai-content-dialog-head">
            <div><span>گزارش بازرسی ساختاری</span><h3 id="intake-file-title" data-intake-file-title>فایل انتخاب‌شده</h3></div>
        </div>
        <div data-intake-file-report></div>
        <div class="product-ingestion-actions">
            <button type="button" class="store-primary-btn" data-intake-file-confirm>تأیید و ذخیره در فضای مدیریت‌شده</button>
            <button type="button" class="store-outline-btn" data-intake-file-reject>رد این فایل</button>
        </div>
    </div>
</div>

<style>
.intake-drop-overlay{position:fixed;inset:16px;z-index:10000;display:grid;place-items:center;border:3px dashed var(--primary-color,#2563eb);border-radius:20px;background:rgba(15,23,42,.78);color:#fff;pointer-events:none}
.intake-drop-overlay[hidden],[data-product-intake] [hidden]{display:none!important}
.intake-drop-overlay>div{display:grid;gap:8px;text-align:center;padding:30px}
.intake-drop-overlay strong{font-size:1.35rem}
.intake-drop-overlay span{opacity:.85}
[data-product-intake] .product-ingestion-report-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:10px;margin:18px 0}
[data-product-intake] .product-ingestion-report-grid>div{padding:14px;border:1px solid var(--border-color,#dbe2ea);border-radius:12px;background:var(--surface-soft,#f8fafc)}
[data-product-intake] .product-ingestion-report-grid small{display:block;color:var(--muted-color,#64748b);margin-bottom:6px}
[data-product-intake] .product-ingestion-report-grid b{display:block;overflow-wrap:anywhere}
[data-product-intake] .product-ingestion-queue{display:grid;gap:8px;margin:14px 0}
[data-product-intake] .product-ingestion-queue>div{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px;border:1px solid var(--border-color,#dbe2ea);border-radius:10px}
[data-product-intake] .product-ingestion-queue small{display:block;color:var(--muted-color,#64748b)}
[data-product-intake] .product-ingestion-actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:16px}
[data-intake-file-modal] [data-intake-file-report]{max-height:55vh;overflow:auto;padding:12px 0}
.intake-archive-table-wrap{max-height:320px;overflow:auto;border:1px solid var(--border-color,#dbe2ea);border-radius:10px}
.intake-archive-table{width:100%;border-collapse:collapse;font-size:.88rem}
.intake-archive-table th,.intake-archive-table td{padding:9px;text-align:right;border-bottom:1px solid var(--border-color,#dbe2ea);vertical-align:top}
.intake-archive-table td:first-child{max-width:320px;overflow-wrap:anywhere}
.intake-archive-table th{position:sticky;top:0;background:var(--surface-soft,#f8fafc)}
[data-intake-file-modal] .product-ingestion-warning{padding:10px;margin:8px 0;border-radius:8px;background:#fff4e5;color:#854d0e}
[data-intake-file-modal] .product-ingestion-info{padding:10px;margin:8px 0;border-radius:8px;background:#eff6ff;color:#1e40af}
@media(max-width:640px){[data-product-intake] .product-ingestion-queue>div{align-items:flex-start;flex-direction:column}}
</style>
<script src="{{ asset('js/product-intake-session.js') }}?v=20261212sequential" defer></script>
