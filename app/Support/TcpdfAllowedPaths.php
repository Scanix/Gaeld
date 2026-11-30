<?php

namespace App\Support;

use Composer\InstalledVersions;

/**
 * Grants TCPDF 7 read access to the local files Gäld renders into PDFs.
 *
 * TCPDF 7 only reads local files below its own directory, the system temp
 * directory, the current working directory and the directory of the running
 * script. A web request runs from public/, so the Swiss QR-bill scissors and
 * corner marks (SVG assets of sprain/swiss-qr-bill) and organization logos
 * on the local disk fall outside that list: the QR-bill PDF fails with
 * "Invalid SVG" and logos are dropped. CLI runs (tests, queue workers)
 * start in the project root, which hides the problem there.
 *
 * TCPDF reads the K_ALLOWED_PATHS constant when its class is first loaded,
 * so this must run before any TCPDF instance is created.
 */
final class TcpdfAllowedPaths
{
    public static function define(): void
    {
        if (defined('K_ALLOWED_PATHS')) {
            return;
        }

        define('K_ALLOWED_PATHS', self::paths());
    }

    /** @return list<string> */
    public static function paths(): array
    {
        $paths = [];

        $qrBillPackage = InstalledVersions::getInstallPath('sprain/swiss-qr-bill');
        if (is_string($qrBillPackage)) {
            $paths[] = $qrBillPackage.'/assets';
        }

        $localDiskRoot = config('filesystems.disks.local.root');
        if (is_string($localDiskRoot) && $localDiskRoot !== '') {
            $paths[] = $localDiskRoot;
        }

        return $paths;
    }
}
