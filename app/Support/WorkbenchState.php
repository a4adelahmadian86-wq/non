<?php

namespace App\Support;

/** وضعیت نمایش ویجت‌های میزکار برای یک کاربر در یک درخواست. */
class WorkbenchState
{
    /** @param array<int,string> $visibleKeys */
    public function __construct(private readonly array $visibleKeys = [], private readonly bool $unrestricted = false)
    {
    }

    public function widgetVisible(string $key): bool
    {
        return $this->unrestricted || in_array($key, $this->visibleKeys, true);
    }
}
