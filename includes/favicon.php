<?php
/**
 * Favicon bersama untuk seluruh halaman MONIKA.
 * Menghitung URL berdasarkan lokasi folder aplikasi, sehingga dapat berjalan
 * di localhost/MONIKA maupun ketika aplikasi dipasang pada document root/domain.
 */
$monikaAppRoot = realpath(__DIR__ . '/..');
$monikaDocumentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
$monikaFaviconBase = '';

if ($monikaAppRoot && $monikaDocumentRoot) {
    $root = str_replace('\\', '/', $monikaDocumentRoot);
    $app  = str_replace('\\', '/', $monikaAppRoot);
    if ($app === $root) {
        $monikaFaviconBase = '';
    } elseif (strpos($app, rtrim($root, '/') . '/') === 0) {
        $monikaFaviconBase = substr($app, strlen(rtrim($root, '/')));
    }
}

$monikaFaviconUrl = rtrim($monikaFaviconBase, '/') . '/favicon.ico';
$monikaFaviconUrl .= '?v=20261203';
?>
<link rel="icon" type="image/x-icon" href="<?php echo htmlspecialchars($monikaFaviconUrl, ENT_QUOTES, 'UTF-8'); ?>">
