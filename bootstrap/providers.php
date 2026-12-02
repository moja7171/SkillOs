<?php

use App\Providers\AppServiceProvider;
use NotificationChannels\WebPush\WebPushServiceProvider;

return [
    AppServiceProvider::class,
    /*
     * Listed explicitly, not left to package auto-discovery (DECISIONS.md §78.2): the host
     * may serve a bootstrap/cache/packages.php built before this package was added, and a
     * deploy that never rebuilds it leaves the channel's report handler unbound, so every
     * push fails ("ReportHandlerInterface is not instantiable"; English OS, commit 913087fe).
     */
    WebPushServiceProvider::class,
];
