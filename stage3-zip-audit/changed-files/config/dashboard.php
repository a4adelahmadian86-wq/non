<?php

return [
    // ویجت‌های صفحه میزکار. ترتیب ثابت است؛ نمایش هر ویجت با میزکار پیش‌فرض نقش و ترجیح کاربر تعیین می‌شود.
    // مجوز واقعی هر ویجت همچنان در خود صفحه و در سمت سرور اعمال می‌شود.
    'widgets' => [
        ['key' => 'widget.overview', 'label' => 'کارت‌های وضعیت من', 'icon' => 'fa-gauge-high'],
        ['key' => 'widget.metrics', 'label' => 'خلاصه فضای کاری', 'icon' => 'fa-chart-simple'],
        ['key' => 'widget.documents', 'label' => 'اسناد اخیر ویرایشگر', 'icon' => 'fa-clock-rotate-left'],
        ['key' => 'widget.account', 'label' => 'وضعیت حساب و میانبرها', 'icon' => 'fa-shield-check'],
        ['key' => 'widget.library', 'label' => 'اسناد کتابخانه', 'icon' => 'fa-folder-open'],
        ['key' => 'widget.projects', 'label' => 'پروژه‌های اخیر', 'icon' => 'fa-diagram-project'],
    ],
    'navigation' => [
        // ───── ۱) میز کار: برای همه ─────
        [
            'key' => 'workspace', 'label' => 'میز کار', 'icon' => 'fa-table-cells-large',
            'items' => [
                ['key' => 'workspace.overview', 'label' => 'نمای کلی', 'icon' => 'fa-grid-2', 'route' => 'dashboard', 'active_unless_query' => ['status']],
                ['key' => 'workspace.recent', 'label' => 'اسناد اخیر', 'icon' => 'fa-clock-rotate-left', 'route' => 'dashboard', 'fragment' => '#editor-documents'],
                ['key' => 'workspace.shortcuts', 'label' => 'میانبرهای سریع', 'icon' => 'fa-bolt', 'route' => 'dashboard', 'fragment' => '#workspace-shortcuts'],
                ['key' => 'workspace.billing', 'label' => 'پلن و سهمیه', 'icon' => 'fa-crown', 'route' => 'platform.billing', 'permission' => 'billing.view', 'scope' => 'own'],
                ['key' => 'club.home', 'label' => 'باشگاه مشتریان', 'icon' => 'fa-gem', 'route' => 'club.show'],
                ['key' => 'workspace.workbench', 'label' => 'تنظیم میزکار', 'icon' => 'fa-sliders', 'route' => 'dashboard.workbench'],
            ],
        ],
        // ───── ۲) فروشگاه و خریدها: محصولات دیجیتال و دوره‌ها ─────
        [
            'key' => 'shop', 'label' => 'فروشگاه و خریدها', 'icon' => 'fa-store',
            'items' => [
                ['key' => 'shop.browse', 'label' => 'فروشگاه', 'icon' => 'fa-bag-shopping', 'route' => 'store'],
                ['key' => 'documents.files', 'label' => 'کتابخانه من (خریدها)', 'icon' => 'fa-book-open-reader', 'route' => 'library', 'permission' => 'documents.view', 'scope' => 'own'],
                ['key' => 'shop.cart', 'label' => 'سبد خرید', 'icon' => 'fa-cart-shopping', 'route' => 'cart'],
                ['key' => 'shop.wishlist', 'label' => 'علاقه‌مندی‌ها', 'icon' => 'fa-heart', 'route' => 'wishlist'],
                ['key' => 'shop.wallet', 'label' => 'کیف پول', 'icon' => 'fa-wallet', 'route' => 'wallet'],
            ],
        ],
        // ───── ۳) خدمات هوشمند: تایپ، ویرایش و پردازش فایل ─────
        [
            'key' => 'editor', 'label' => 'ویرایشگر و خدمات هوشمند', 'icon' => 'fa-pen-ruler',
            'items' => [
                ['key' => 'editor.start', 'label' => 'ویرایشگر', 'icon' => 'fa-pen-to-square', 'route' => 'editor', 'permission' => 'documents.create', 'scope' => 'own'],
                ['key' => 'editor.project', 'label' => 'پروژه جدید', 'icon' => 'fa-square-plus', 'route' => 'projects.create', 'permission' => 'documents.create', 'scope' => 'own'],
                ['key' => 'editor.drafts', 'label' => 'پیش‌نویس‌ها', 'icon' => 'fa-file-pen', 'route' => 'dashboard', 'query' => ['status' => 'draft'], 'permission' => 'documents.view', 'scope' => 'own'],
                ['key' => 'editor.favorites', 'label' => 'موارد مورد علاقه', 'icon' => 'fa-star', 'route' => 'platform.documents', 'query' => ['favorite' => 1], 'permission' => 'documents.view', 'scope' => 'own'],
                ['key' => 'ai.history', 'label' => 'تاریخچه دستیار هوشمند', 'icon' => 'fa-clock-rotate-left', 'route' => 'assistant.history', 'permission' => 'ai.use', 'scope' => 'own'],
            ],
        ],
        // ───── ۴) اسناد و فایل‌ها ─────
        [
            'key' => 'documents', 'label' => 'اسناد و فایل‌ها', 'icon' => 'fa-folder-open',
            'items' => [
                ['key' => 'documents.mine', 'label' => 'اسناد من', 'icon' => 'fa-file-lines', 'route' => 'platform.documents', 'active_unless_query' => ['favorite', 'trashed', 'shared', 'folder'], 'permission' => 'documents.view', 'scope' => 'own'],
                ['key' => 'documents.folders', 'label' => 'پوشه‌ها', 'icon' => 'fa-folder-tree', 'route' => 'platform.documents', 'fragment' => '#folder-panel', 'active_when_query' => ['folder'], 'permission' => 'documents.view', 'scope' => 'own'],
                ['key' => 'documents.shared', 'label' => 'اشتراک‌گذاری‌ها', 'icon' => 'fa-share-nodes', 'route' => 'platform.documents', 'query' => ['shared' => 1], 'permission' => 'documents.share', 'scope' => 'own'],
                ['key' => 'documents.deleted', 'label' => 'موارد حذف‌شده', 'icon' => 'fa-trash-can', 'route' => 'platform.documents', 'query' => ['trashed' => 1], 'permission' => 'documents.delete', 'scope' => 'own'],
            ],
        ],
        // ───── ۵) ارتباطات و پشتیبانی ─────
        [
            'key' => 'support_desk', 'label' => 'پشتیبانی', 'icon' => 'fa-headset',
            'items' => [
                ['key' => 'support.my', 'label' => 'گفتگوهای من', 'icon' => 'fa-comments', 'route' => 'support', 'permission' => 'support.use', 'scope' => 'own'],
                ['key' => 'support.new', 'label' => 'تیکت جدید', 'icon' => 'fa-plus', 'route' => 'support.create.form', 'permission' => 'support.use', 'scope' => 'own'],
                ['key' => 'support.manage', 'label' => 'میز پشتیبانی (تیکت‌ها)', 'icon' => 'fa-inbox', 'route' => 'admin.support.management', 'admin_only' => true],
                ['key' => 'support.report', 'label' => 'گزارش پشتیبانی / SLA', 'icon' => 'fa-chart-line', 'route' => 'admin.support.report', 'admin_only' => true],
                ['key' => 'support.sms', 'label' => 'تنظیمات پیامک پشتیبانی', 'icon' => 'fa-comment-sms', 'route' => 'admin.support.sms', 'admin_only' => true],
            ],
        ],
        [
            'key' => 'notifications', 'label' => 'اعلان‌ها و پیام‌ها', 'icon' => 'fa-bell',
            'items' => [
                ['key' => 'notifications.center', 'label' => 'مرکز ارتباطات', 'icon' => 'fa-tower-broadcast', 'route' => 'platform.communications'],
                ['key' => 'notifications.inbox', 'label' => 'صندوق اعلان‌ها', 'icon' => 'fa-bell', 'route' => 'platform.notifications'],
                ['key' => 'notifications.alerts', 'label' => 'اعلانات سرویس', 'icon' => 'fa-bullhorn', 'route' => 'announcements'],
                ['key' => 'collaboration.messenger', 'label' => 'پیام‌رسان داخلی', 'icon' => 'fa-comments', 'route' => 'messenger.index', 'permission' => 'messenger.use'],
                ['key' => 'notifications.manage', 'label' => 'مدیریت اعلان‌ها', 'icon' => 'fa-sliders', 'route' => 'admin.announcements.index', 'admin_only' => true],
            ],
        ],
        // ───── ۶) کارکنان و مدیران: تیم، گزارش، اتوماسیون ─────
        [
            'key' => 'collaboration', 'label' => 'تیم و همکاری', 'icon' => 'fa-people-group',
            'items' => [
                ['key' => 'collaboration.teams', 'label' => 'تیم‌ها و سازمان‌ها', 'icon' => 'fa-user-group', 'route' => 'admin.organizations', 'exclude_admin' => true, 'permission' => 'organization.manage', 'scope' => 'organization'],
                ['key' => 'collaboration.members', 'label' => 'اعضای سازمان', 'icon' => 'fa-users', 'route' => 'admin.users', 'exclude_admin' => true, 'permission' => 'users.view', 'scope' => 'organization'],
                ['key' => 'automation.workflows', 'label' => 'گردش‌های کار', 'icon' => 'fa-route', 'route' => 'platform.workflows', 'permission' => 'workflows.view', 'scope' => 'team'],
                ['key' => 'reports.overview', 'label' => 'گزارش‌ها و تحلیل', 'icon' => 'fa-chart-pie', 'route' => 'admin.analytics', 'permission' => 'reports.team', 'scope' => 'team'],
            ],
        ],
        // ───── ۷) مدیریت فروشگاه (دسترسی بر پایه بخش‌های کنسول مدیریت) ─────
        [
            'key' => 'store_admin', 'label' => 'مدیریت فروشگاه', 'icon' => 'fa-boxes-stacked',
            'items' => [
                ['key' => 'store.products', 'label' => 'محصولات و دوره‌ها', 'icon' => 'fa-boxes-stacked', 'route' => 'admin.store.index', 'section' => 'store'],
                ['key' => 'store.create', 'label' => 'افزودن محصول جدید', 'icon' => 'fa-circle-plus', 'route' => 'admin.store.create', 'section' => 'store'],
                ['key' => 'store.operations', 'label' => 'عملیات و پردازش محصولات', 'icon' => 'fa-gears', 'route' => 'admin.store.operations', 'section' => 'store'],
                ['key' => 'store.coupons', 'label' => 'کدهای تخفیف و پیشنهاد', 'icon' => 'fa-ticket', 'route' => 'admin.store-coupons.index', 'section' => 'marketing'],
                ['key' => 'store.discussions', 'label' => 'نظرات و پرسش‌ها', 'icon' => 'fa-comments', 'route' => 'admin.discussions.index', 'section' => 'store'],
                ['key' => 'store.reports', 'label' => 'گزارش‌های جامعه', 'icon' => 'fa-flag', 'route' => 'admin.discussion-reports.index', 'section' => 'store'],
            ],
        ],
        [
            'key' => 'crm', 'label' => 'مشتریان و بازاریابی', 'icon' => 'fa-address-card',
            'items' => [
                ['key' => 'crm.customers', 'label' => 'مدیریت مشتریان', 'icon' => 'fa-address-card', 'route' => 'admin.crm.customers.index', 'section' => 'users'],
                ['key' => 'crm.projects', 'label' => 'پروژه‌ها و پرونده مشتریان', 'icon' => 'fa-diagram-project', 'route' => 'admin.crm.projects.index', 'section' => 'users'],
                ['key' => 'crm.followups', 'label' => 'پیگیری‌ها', 'icon' => 'fa-calendar-check', 'route' => 'admin.crm.followups.index', 'section' => 'users'],
                ['key' => 'crm.marketing', 'label' => 'کمپین‌های بازاریابی', 'icon' => 'fa-bullseye', 'route' => 'admin.crm.marketing.index', 'section' => 'marketing'],
            ],
        ],
        [
            'key' => 'finance', 'label' => 'مالی و اشتراک‌ها', 'icon' => 'fa-coins',
            'items' => [
                ['key' => 'reports.finance', 'label' => 'مالی و پرداخت‌ها', 'icon' => 'fa-coins', 'route' => 'admin.finance', 'section' => 'finance'],
                ['key' => 'organization.plans', 'label' => 'پلن‌ها و اشتراک‌ها', 'icon' => 'fa-crown', 'route' => 'admin.plans', 'section' => 'plans'],
                ['key' => 'finance.pricing', 'label' => 'قیمت‌گذاری خدمات', 'icon' => 'fa-tags', 'route' => 'admin.index', 'fragment' => '#pricing', 'section' => 'pricing'],
            ],
        ],
        // ───── ۸) کاربران، نقش‌ها و حاکمیت ─────
        [
            'key' => 'access', 'label' => 'کاربران و دسترسی‌ها', 'icon' => 'fa-user-lock',
            'items' => [
                ['key' => 'access.users', 'label' => 'کاربران', 'icon' => 'fa-users', 'route' => 'admin.users', 'admin_only' => true, 'permission' => 'users.view', 'scope' => 'organization'],
                ['key' => 'access.roles', 'label' => 'نقش‌ها و مجوزها', 'icon' => 'fa-key', 'route' => 'admin.access', 'admin_only' => true, 'permission' => 'access.manage', 'scope' => 'global'],
                ['key' => 'access.governance', 'label' => 'حاکمیت، مسئولیت‌ها و چرخه حساب', 'icon' => 'fa-sitemap', 'route' => 'governance.show', 'governance' => true],
                ['key' => 'organization.profile', 'label' => 'مدیریت سازمان‌ها', 'icon' => 'fa-id-card', 'route' => 'admin.organizations', 'admin_only' => true, 'permission' => 'organization.manage', 'scope' => 'organization'],
            ],
        ],
        // ───── ۹) سیستم، امنیت و تنظیمات ─────
        [
            'key' => 'security', 'label' => 'امنیت و پایش سامانه', 'icon' => 'fa-shield-halved',
            'items' => [
                ['key' => 'workspace.status', 'label' => 'مرکز عملیات و وضعیت سیستم', 'icon' => 'fa-heart-pulse', 'route' => 'admin.index', 'fragment' => '#operations', 'admin_only' => true],
                ['key' => 'security.audit', 'label' => 'گزارش ممیزی', 'icon' => 'fa-clipboard-list', 'route' => 'admin.audit', 'admin_only' => true, 'permission' => 'audit.view', 'scope' => 'global'],
                ['key' => 'security.health', 'label' => 'سلامت و پایش سامانه', 'icon' => 'fa-heart-pulse', 'route' => 'admin.observability.index', 'section' => 'audit'],
                ['key' => 'security.storage', 'label' => 'فضای ذخیره‌سازی و بکاپ', 'icon' => 'fa-hard-drive', 'route' => 'admin.storage.index', 'section' => 'storage'],
            ],
        ],
        [
            'key' => 'settings', 'label' => 'تنظیمات سامانه', 'icon' => 'fa-gear',
            'items' => [
                ['key' => 'ai.models', 'label' => 'تنظیمات مرکزی هوش مصنوعی', 'icon' => 'fa-sliders', 'route' => 'admin.index', 'fragment' => '#ai-settings', 'admin_only' => true, 'permission' => 'ai.manage', 'scope' => 'global'],
                ['key' => 'settings.providers', 'label' => 'ارائه‌دهندگان و سرویس صوتی', 'icon' => 'fa-server', 'route' => 'admin.index', 'fragment' => '#voice-settings', 'admin_only' => true, 'permission' => 'ai.manage', 'scope' => 'global'],
                ['key' => 'settings.integrations', 'label' => 'یکپارچه‌سازی‌ها', 'icon' => 'fa-plug', 'route' => 'admin.integrations', 'admin_only' => true, 'permission' => 'integrations.manage', 'scope' => 'global'],
                ['key' => 'settings.email', 'label' => 'ایمیل', 'icon' => 'fa-envelope', 'route' => 'admin.emails', 'admin_only' => true, 'permission' => 'settings.manage', 'scope' => 'global'],
                ['key' => 'settings.social', 'label' => 'شبکه‌های اجتماعی', 'icon' => 'fa-share-nodes', 'route' => 'admin.social', 'section' => 'social'],
                ['key' => 'settings.cms', 'label' => 'مدیریت محتوای سایت', 'icon' => 'fa-newspaper', 'route' => 'admin.cms', 'admin_only' => true, 'permission' => 'settings.manage', 'scope' => 'global'],
            ],
        ],
    ],
];
