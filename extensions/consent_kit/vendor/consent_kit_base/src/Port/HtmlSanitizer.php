<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase\Port;

interface HtmlSanitizer
{
    /** Safe link target (http(s), mailto, tel, relative) or '' */
    public function safeHref(string $href): string;
}
