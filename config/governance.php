<?php

return [
    // نقش‌های قدیمی (users.role) که «مدیر ارشد» محسوب می‌شوند: خارج از محدوده فقط پیشنهاد می‌دهند.
    'senior_roles' => ['organization_manager', 'senior_manager'],

    // مهلت بازیابی حساب پس از درخواست حذف (روز).
    'deletion_grace_days' => 30,

    // حداکثر عمق سلسله‌مراتب دپارتمان.
    'max_department_depth' => 8,
];
