<?php

return [
    // ویجت‌های صفحه میزکار. ترتیب ثابت است؛ نمایش هر ویجت با میزکار پیش‌فرض نقش و ترجیح کاربر تعیین می‌شود.
    // مجوز واقعی هر ویجت همچنان در خود صفحه و در سمت سرور اعمال می‌شود.
    'widgets' => [
        ['key' => 'widget.metrics', 'label' => 'خلاصه فضای کاری', 'icon' => 'fa-chart-simple'],
        ['key' => 'widget.documents', 'label' => 'اسناد اخیر ویرایشگر', 'icon' => 'fa-clock-rotate-left'],
        ['key' => 'widget.account', 'label' => 'وضعیت حساب و میانبرها', 'icon' => 'fa-shield-check'],
        ['key' => 'widget.library', 'label' => 'اسناد کتابخانه', 'icon' => 'fa-folder-open'],
        ['key' => 'widget.projects', 'label' => 'پروژه‌های اخیر', 'icon' => 'fa-diagram-project'],
    ],
    'navigation' => [
        [
            'key' => 'workspace', 'label' => 'میز کار', 'icon' => 'fa-table-cells-large',
            'items' => [
                ['key' => 'workspace.overview', 'label' => 'نمای کلی', 'icon' => 'fa-grid-2', 'route' => 'dashboard', 'active_unless_query' => ['status']],
                ['key' => 'workspace.recent', 'label' => 'اسناد اخیر', 'icon' => 'fa-clock-rotate-left', 'route' => 'dashboard', 'fragment' => '#editor-documents', 'permission' => 'documents.view', 'scope' => 'own'],
                ['key' => 'workspace.tasks', 'label' => 'وظایف من', 'icon' => 'fa-list-check', 'planned' => true],
                ['key' => 'workspace.action', 'label' => 'موارد نیازمند اقدام', 'icon' => 'fa-bell-exclamation', 'planned' => true],
                ['key' => 'workspace.shortcuts', 'label' => 'میانبرهای سریع', 'icon' => 'fa-bolt', 'route' => 'dashboard', 'fragment' => '#workspace-shortcuts'],
                ['key' => 'workspace.billing', 'label' => 'پلن و سهمیه', 'icon' => 'fa-crown', 'route' => 'platform.billing', 'permission' => 'billing.view', 'scope' => 'own'],
                ['key' => 'workspace.status', 'label' => 'وضعیت سیستم', 'icon' => 'fa-heart-pulse', 'route' => 'admin.index', 'fragment' => '#operations', 'admin_only' => true, 'permission' => 'system.audit', 'scope' => 'global'],
            ],
        ],
        [
            'key' => 'support_desk', 'label' => 'پشتیبانی', 'icon' => 'fa-headset',
            'items' => [
                ['key' => 'support.my', 'label' => 'گفتگوهای من', 'icon' => 'fa-comments', 'route' => 'support', 'permission' => 'support.use', 'scope' => 'own'],
                ['key' => 'support.new', 'label' => 'تیکت جدید', 'icon' => 'fa-plus', 'route' => 'support.create.form', 'permission' => 'support.use', 'scope' => 'own'],
                ['key' => 'support.manage', 'label' => 'میز پشتیبانی (تیکت‌ها)', 'icon' => 'fa-inbox', 'route' => 'admin.support.management', 'admin_section' => 'support_inbox'],
                ['key' => 'support.report', 'label' => 'گزارش پشتیبانی / SLA', 'icon' => 'fa-chart-line', 'route' => 'admin.support.report', 'admin_section' => 'support_admin'],
                ['key' => 'support.sms', 'label' => 'تنظیمات پیامک پشتیبانی', 'icon' => 'fa-comment-sms', 'route' => 'admin.support.sms', 'admin_section' => 'support_admin'],
                ['key' => 'support.announcements', 'label' => 'اعلانات داشبورد', 'icon' => 'fa-bullhorn', 'planned' => true, 'admin_only' => true],
            ],
        ],
        [
            'key' => 'documents', 'label' => 'اسناد و فایل‌ها', 'icon' => 'fa-folder-open',
            'items' => [
                ['key' => 'documents.all', 'label' => 'همه اسناد', 'icon' => 'fa-files', 'planned' => true, 'permission' => 'documents.view', 'scope' => 'global', 'admin_only' => true],
                ['key' => 'documents.mine', 'label' => 'اسناد من', 'icon' => 'fa-file-lines', 'route' => 'platform.documents', 'active_unless_query' => ['favorite', 'trashed', 'shared', 'folder'], 'permission' => 'documents.view', 'scope' => 'own'],
                ['key' => 'documents.recent', 'label' => 'اسناد اخیر', 'icon' => 'fa-clock-rotate-left', 'planned' => true, 'permission' => 'documents.view', 'scope' => 'own'],
                ['key' => 'documents.files', 'label' => 'فایل‌ها', 'icon' => 'fa-folder', 'route' => 'library', 'permission' => 'documents.view', 'scope' => 'own'],
                ['key' => 'documents.folders', 'label' => 'پوشه‌ها', 'icon' => 'fa-folder-tree', 'route' => 'platform.documents', 'fragment' => '#folder-panel', 'active_when_query' => ['folder'], 'permission' => 'documents.view', 'scope' => 'own'],
                ['key' => 'documents.shared', 'label' => 'اشتراک‌گذاری‌ها', 'icon' => 'fa-share-nodes', 'route' => 'platform.documents', 'query' => ['shared' => 1], 'permission' => 'documents.share', 'scope' => 'own'],
                ['key' => 'documents.deleted', 'label' => 'موارد حذف‌شده', 'icon' => 'fa-trash-can', 'route' => 'platform.documents', 'query' => ['trashed' => 1], 'permission' => 'documents.delete', 'scope' => 'own'],
                ['key' => 'documents.archive', 'label' => 'بایگانی', 'icon' => 'fa-box-archive', 'planned' => true, 'permission' => 'documents.view', 'scope' => 'own'],
            ],
        ],
        [
            'key' => 'editor', 'label' => 'ویرایشگر', 'icon' => 'fa-pen-ruler',
            'items' => [
                ['key' => 'editor.start', 'label' => 'ویرایشگر', 'icon' => 'fa-pen-to-square', 'route' => 'editor', 'permission' => 'documents.create', 'scope' => 'own'],
                ['key' => 'editor.recent', 'label' => 'اسناد اخیر', 'icon' => 'fa-clock-rotate-left', 'planned' => true, 'permission' => 'documents.view', 'scope' => 'own'],
                ['key' => 'editor.templates', 'label' => 'قالب‌ها', 'icon' => 'fa-layer-group', 'planned' => true],
                ['key' => 'editor.drafts', 'label' => 'پیش‌نویس‌ها', 'icon' => 'fa-file-pen', 'route' => 'dashboard', 'query' => ['status' => 'draft'], 'permission' => 'documents.view', 'scope' => 'own'],
                ['key' => 'editor.favorites', 'label' => 'موارد مورد علاقه', 'icon' => 'fa-star', 'route' => 'platform.documents', 'query' => ['favorite' => 1], 'permission' => 'documents.view', 'scope' => 'own'],
            ],
        ],
        [
            'key' => 'automation', 'label' => 'اتوماسیون و گردش کار', 'icon' => 'fa-diagram-project',
            'items' => [
                ['key' => 'automation.workflows', 'label' => 'گردش‌های کار', 'icon' => 'fa-route', 'route' => 'platform.workflows', 'permission' => 'workflows.view', 'scope' => 'team'],
                ['key' => 'automation.processes', 'label' => 'فرآیندها', 'icon' => 'fa-diagram-next', 'planned' => true, 'permission' => 'workflows.manage', 'scope' => 'organization'],
                ['key' => 'automation.rules', 'label' => 'قواعد خودکار', 'icon' => 'fa-gears', 'planned' => true, 'permission' => 'workflows.manage', 'scope' => 'organization'],
                ['key' => 'automation.jobs', 'label' => 'صف کارها', 'icon' => 'fa-bars-progress', 'planned' => true, 'permission' => 'workflows.view', 'scope' => 'organization'],
                ['key' => 'automation.history', 'label' => 'تاریخچه اجرا', 'icon' => 'fa-clock-rotate-left', 'planned' => true, 'permission' => 'workflows.view', 'scope' => 'organization'],
            ],
        ],
        [
            'key' => 'ai', 'label' => 'هوش مصنوعی', 'icon' => 'fa-robot',
            'items' => [
                ['key' => 'ai.assistant', 'label' => 'دستیار هوشمند', 'icon' => 'fa-wand-magic-sparkles', 'planned' => true, 'permission' => 'ai.use', 'scope' => 'own'],
                ['key' => 'ai.history', 'label' => 'تاریخچه گفتگوها', 'icon' => 'fa-clock-rotate-left', 'route' => 'assistant.history', 'permission' => 'ai.use', 'scope' => 'own'],
                ['key' => 'ai.models', 'label' => 'تنظیمات مرکزی AI', 'icon' => 'fa-sliders', 'route' => 'admin.index', 'fragment' => '#ai-settings', 'admin_section' => 'settings'],
                ['key' => 'ai.providers', 'label' => 'ارائه‌دهندگان AI', 'icon' => 'fa-brain', 'route' => 'admin.index', 'fragment' => '#groq-settings', 'admin_section' => 'ai_providers'],
                ['key' => 'ai.pricing', 'label' => 'قیمت‌گذاری خدمات', 'icon' => 'fa-tags', 'route' => 'admin.index', 'fragment' => '#pricing', 'admin_section' => 'pricing'],
                ['key' => 'ai.usage', 'label' => 'مصرف هوش مصنوعی', 'icon' => 'fa-chart-simple', 'planned' => true, 'permission' => 'reports.team', 'scope' => 'organization'],
            ],
        ],
        [
            'key' => 'collaboration', 'label' => 'تیم و همکاری', 'icon' => 'fa-people-group',
            'items' => [
                ['key' => 'collaboration.messenger', 'label' => 'پیام‌رسان داخلی', 'icon' => 'fa-comments', 'route' => 'messenger.index', 'permission' => 'messenger.use'],
                ['key' => 'collaboration.teams', 'label' => 'تیم‌ها و سازمان‌ها', 'icon' => 'fa-user-group', 'route' => 'admin.organizations', 'exclude_admin' => true, 'admin_section' => 'organizations'],
                ['key' => 'collaboration.members', 'label' => 'اعضای سازمان', 'icon' => 'fa-users', 'route' => 'admin.users', 'exclude_admin' => true, 'admin_section' => 'users'],
                ['key' => 'collaboration.proposals', 'label' => 'پیشنهادها و حاکمیت', 'icon' => 'fa-scale-balanced', 'route' => 'governance.show', 'governance_panel' => true],
                ['key' => 'collaboration.roles', 'label' => 'نقش‌ها', 'icon' => 'fa-user-shield', 'planned' => true, 'admin_only' => true, 'permission' => 'access.manage', 'scope' => 'global'],
                ['key' => 'collaboration.invites', 'label' => 'دعوت‌ها', 'icon' => 'fa-envelope-open-text', 'planned' => true, 'permission' => 'team.manage', 'scope' => 'organization'],
            ],
        ],
        [
            'key' => 'reports', 'label' => 'گزارش‌ها و تحلیل‌ها', 'icon' => 'fa-chart-line',
            'items' => [
                ['key' => 'reports.admin_overview', 'label' => 'نمای کلی عملیات', 'icon' => 'fa-grid-2', 'route' => 'admin.index', 'admin_only' => true, 'admin_section' => 'overview'],
                ['key' => 'reports.overview', 'label' => 'نمای گزارش‌ها', 'icon' => 'fa-chart-pie', 'route' => 'admin.analytics', 'admin_section' => 'analytics'],
                ['key' => 'reports.usage', 'label' => 'مصرف منابع', 'icon' => 'fa-gauge-high', 'planned' => true, 'permission' => 'reports.team', 'scope' => 'team'],
                ['key' => 'reports.finance', 'label' => 'گزارش مالی', 'icon' => 'fa-coins', 'route' => 'admin.finance', 'admin_section' => 'finance'],
                ['key' => 'reports.observability', 'label' => 'سلامت و پایش سامانه', 'icon' => 'fa-heart-pulse', 'route' => 'admin.observability.index', 'admin_section' => 'audit'],
                ['key' => 'reports.exports', 'label' => 'خروجی‌ها', 'icon' => 'fa-file-export', 'planned' => true, 'permission' => 'reports.team', 'scope' => 'team'],
            ],
        ],
        [
            'key' => 'notifications', 'label' => 'اعلان‌ها و پیام‌ها', 'icon' => 'fa-bell',
            'items' => [
                ['key' => 'notifications.center', 'label' => 'مرکز ارتباطات', 'icon' => 'fa-tower-broadcast', 'route' => 'platform.communications'],
                ['key' => 'notifications.inbox', 'label' => 'صندوق اعلان‌ها', 'icon' => 'fa-bell', 'route' => 'platform.notifications'],
                ['key' => 'notifications.alerts', 'label' => 'اعلانات سرویس', 'icon' => 'fa-bullhorn', 'route' => 'announcements'],
                ['key' => 'notifications.manage', 'label' => 'مدیریت اعلان‌ها', 'icon' => 'fa-sliders', 'route' => 'admin.announcements.index', 'admin_section' => 'announcements'],
                ['key' => 'notifications.admin_communications', 'label' => 'مرکز ارتباطات مدیریت', 'icon' => 'fa-tower-broadcast', 'route' => 'admin.communications.index', 'admin_section' => 'support_admin'],
            ],
        ],
        [
            'key' => 'access', 'label' => 'مدیریت کاربران و دسترسی‌ها', 'icon' => 'fa-user-lock',
            'items' => [
                ['key' => 'access.users', 'label' => 'کاربران', 'icon' => 'fa-users', 'route' => 'admin.users', 'admin_only' => true, 'admin_section' => 'users'],
                ['key' => 'access.crm_projects', 'label' => 'پروژه‌ها و پرونده مشتریان', 'icon' => 'fa-diagram-project', 'route' => 'admin.crm.projects.index', 'admin_section' => 'users'],
                ['key' => 'access.crm_customers', 'label' => 'مدیریت مشتریان', 'icon' => 'fa-address-card', 'route' => 'admin.crm.customers.index', 'admin_section' => 'users'],
                ['key' => 'access.crm_followups', 'label' => 'پیگیری‌ها', 'icon' => 'fa-calendar-check', 'route' => 'admin.crm.followups.index', 'admin_section' => 'users'],
                ['key' => 'access.crm_marketing', 'label' => 'کمپین‌های بازاریابی', 'icon' => 'fa-bullseye', 'route' => 'admin.crm.marketing.index', 'admin_section' => 'marketing'],
                ['key' => 'access.store_coupons', 'label' => 'کدهای تخفیف و پیشنهاد هوشمند', 'icon' => 'fa-ticket', 'route' => 'admin.store-coupons.index', 'admin_section' => 'marketing'],
                ['key' => 'access.roles', 'label' => 'نقش‌ها و مجوزها', 'icon' => 'fa-key', 'route' => 'admin.access', 'admin_section' => 'access'],
                ['key' => 'access.sessions', 'label' => 'نشست‌های فعال', 'icon' => 'fa-desktop', 'planned' => true, 'admin_only' => true, 'permission' => 'audit.view', 'scope' => 'global'],
            ],
        ],
        [
            'key' => 'organization', 'label' => 'مدیریت سازمان', 'icon' => 'fa-building',
            'items' => [
                ['key' => 'organization.profile', 'label' => 'مدیریت سازمان‌ها', 'icon' => 'fa-id-card', 'route' => 'admin.organizations', 'admin_only' => true, 'admin_section' => 'organizations'],
                ['key' => 'organization.billing', 'label' => 'صورتحساب سازمان', 'icon' => 'fa-file-invoice-dollar', 'planned' => true, 'admin_only' => true, 'permission' => 'finance.view', 'scope' => 'organization'],
                ['key' => 'organization.plans', 'label' => 'پلن‌ها', 'icon' => 'fa-crown', 'route' => 'admin.plans', 'admin_section' => 'plans'],
            ],
        ],
        [
            'key' => 'security', 'label' => 'امنیت و نظارت', 'icon' => 'fa-shield-halved',
            'items' => [
                ['key' => 'security.audit', 'label' => 'گزارش ممیزی', 'icon' => 'fa-clipboard-list', 'route' => 'admin.audit', 'admin_section' => 'audit'],
                ['key' => 'security.logs', 'label' => 'لاگ‌ها', 'icon' => 'fa-list-ul', 'planned' => true, 'admin_only' => true, 'permission' => 'audit.view', 'scope' => 'global'],
                ['key' => 'security.alerts', 'label' => 'هشدارهای امنیتی', 'icon' => 'fa-triangle-exclamation', 'planned' => true, 'admin_only' => true, 'permission' => 'audit.view', 'scope' => 'global'],
            ],
        ],
        [
            'key' => 'store_operations', 'label' => 'عملیات فروشگاه', 'icon' => 'fa-store',
            'items' => [
                ['key' => 'store.products', 'label' => 'محصولات و دوره‌ها', 'icon' => 'fa-boxes-stacked', 'route' => 'admin.store.index', 'admin_section' => 'store'],
                ['key' => 'store.operations', 'label' => 'عملیات و پردازش محصولات', 'icon' => 'fa-gears', 'route' => 'admin.store.operations', 'admin_section' => 'store'],
                ['key' => 'store.discussions', 'label' => 'نظرات و پرسش‌ها', 'icon' => 'fa-comments', 'route' => 'admin.discussions.index', 'admin_section' => 'store'],
                ['key' => 'store.discussion_reports', 'label' => 'گزارش‌های جامعه', 'icon' => 'fa-flag', 'route' => 'admin.discussion-reports.index', 'admin_section' => 'store'],
                ['key' => 'store.create', 'label' => 'افزودن محصول جدید', 'icon' => 'fa-circle-plus', 'route' => 'admin.store.create', 'admin_section' => 'store'],
            ],
        ],
        [
            'key' => 'settings', 'label' => 'تنظیمات', 'icon' => 'fa-gear',
            'items' => [
                ['key' => 'settings.account', 'label' => 'تنظیمات حساب', 'icon' => 'fa-user-gear', 'planned' => true],
                ['key' => 'settings.preferences', 'label' => 'ترجیحات', 'icon' => 'fa-sliders', 'planned' => true],
                ['key' => 'settings.finance', 'label' => 'مالی', 'icon' => 'fa-wallet', 'planned' => true, 'admin_only' => true, 'permission' => 'finance.view', 'scope' => 'organization'],
                ['key' => 'settings.email', 'label' => 'ایمیل', 'icon' => 'fa-envelope', 'route' => 'admin.emails', 'admin_section' => 'emails'],
                ['key' => 'settings.integrations', 'label' => 'یکپارچه‌سازی‌ها', 'icon' => 'fa-plug', 'route' => 'admin.integrations', 'admin_section' => 'integrations'],
                ['key' => 'settings.storage', 'label' => 'فضای ذخیره‌سازی و بکاپ', 'icon' => 'fa-hard-drive', 'route' => 'admin.storage.index', 'admin_section' => 'storage'],
                ['key' => 'settings.social', 'label' => 'شبکه‌های اجتماعی', 'icon' => 'fa-share-nodes', 'route' => 'admin.social', 'admin_section' => 'social'],
                ['key' => 'settings.providers', 'label' => 'سرویس‌های صوتی', 'icon' => 'fa-server', 'route' => 'admin.index', 'fragment' => '#voice-settings', 'admin_section' => 'voice'],
                ['key' => 'settings.cms', 'label' => 'مدیریت محتوا', 'icon' => 'fa-newspaper', 'route' => 'admin.cms', 'admin_section' => 'cms'],
            ],
        ],
    ],
];
