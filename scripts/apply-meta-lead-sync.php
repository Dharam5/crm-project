<?php

$root = dirname(__DIR__);
$routesPath = $root . '/routes/web.php';
$settingsPath = $root . '/resources/views/settings/index.blade.php';
$serviceSource = $root . '/patch/app/Services/MetaLeadSyncService.php';
$controllerSource = $root . '/patch/app/Http/Controllers/MetaLeadSyncController.php';
$panelSource = $root . '/patch/resources/views/meta/sync-panel.blade.php';

$required = [$routesPath, $settingsPath, $serviceSource, $controllerSource, $panelSource];
foreach ($required as $file) {
    if (!is_file($file)) {
        fwrite(STDERR, "Preflight failed: required file missing: {$file}\nNo project files changed.\n");
        exit(1);
    }
}

$routeText = file_get_contents($routesPath);
$viewText = file_get_contents($settingsPath);
if ($routeText === false || $viewText === false) {
    fwrite(STDERR, "Preflight failed: could not read routes or Settings view. No project files changed.\n");
    exit(1);
}

$routeMarker = "Route::get('/integrations/meta/connect'";
$routeCode = "Route::post('/integrations/meta/sync', [\\App\\Http\\Controllers\\MetaLeadSyncController::class, 'sync'])->middleware('throttle:3,1')->name('meta.sync');";
$hasRoute = strpos($routeText, "name('meta.sync')") !== false;
if (!$hasRoute && strpos($routeText, $routeMarker) === false) {
    fwrite(STDERR, "Preflight failed: could not find the existing Meta OAuth route inside routes/web.php. No project files changed.\n");
    exit(1);
}

$include = "@include('meta.sync-panel')";
$hasInclude = strpos($viewText, $include) !== false;
$metaCloseMarker = "    </section>\n</div>\n\n{{-- ── WHATSAPP";
if (!$hasInclude && strpos($viewText, $metaCloseMarker) === false) {
    fwrite(STDERR, "Preflight failed: could not find the end of the Meta Leads panel before the WhatsApp tab. No project files changed.\n");
    exit(1);
}

// Build every modified file in memory before creating backups or writing anything.
$newRoutes = $hasRoute ? $routeText : str_replace($routeMarker, $routeCode . "\n" . $routeMarker, $routeText);
$newView = $hasInclude ? $viewText : str_replace($metaCloseMarker, "    </section>\n\n    " . $include . "\n</div>\n\n{{-- ── WHATSAPP", $viewText);

$targets = [
    $routesPath => $newRoutes,
    $settingsPath => $newView,
    $root . '/app/Services/MetaLeadSyncService.php' => file_get_contents($serviceSource),
    $root . '/app/Http/Controllers/MetaLeadSyncController.php' => file_get_contents($controllerSource),
    $root . '/resources/views/meta/sync-panel.blade.php' => file_get_contents($panelSource),
];
foreach ($targets as $path => $contents) {
    if ($contents === false) {
        fwrite(STDERR, "Preflight failed while reading patch content. No project files changed.\n");
        exit(1);
    }
}

$backupDir = $root . '/storage/app/meta-sync-backups/' . date('Ymd_His');
if (!mkdir($backupDir, 0750, true) && !is_dir($backupDir)) {
    fwrite(STDERR, "Could not create backup directory. No project files changed.\n");
    exit(1);
}

$existingTargets = [$routesPath, $settingsPath,
    $root . '/app/Services/MetaLeadSyncService.php',
    $root . '/app/Http/Controllers/MetaLeadSyncController.php',
    $root . '/resources/views/meta/sync-panel.blade.php'];
foreach ($existingTargets as $path) {
    if (is_file($path)) {
        $relative = ltrim(substr($path, strlen($root)), '/');
        $backup = $backupDir . '/' . $relative;
        if (!is_dir(dirname($backup))) {
            mkdir(dirname($backup), 0750, true);
        }
        if (!copy($path, $backup)) {
            fwrite(STDERR, "Backup failed for {$relative}. No project files changed.\n");
            exit(1);
        }
    }
}

foreach ($targets as $path => $contents) {
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        fwrite(STDERR, "Could not create destination directory for {$path}. Restore from: {$backupDir}\n");
        exit(1);
    }
    if (file_put_contents($path, $contents, LOCK_EX) === false) {
        fwrite(STDERR, "Write failed for {$path}. Restore backups from: {$backupDir}\n");
        exit(1);
    }
}

echo "Meta Lead Sync patch installed.\n";
echo "Backup directory: {$backupDir}\n";
echo "Route: POST /integrations/meta/sync (inside the existing authenticated route group)\n";
echo "Settings panel: inserted inside the Meta Leads tab.\n";
