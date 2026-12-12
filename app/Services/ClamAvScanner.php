<?php

namespace App\\Services;

use Symfony\\Component\\Process\\Process;
use Throwable;

class ClamAvScanner
{
    /**
     * Scan a local quarantined file. An unavailable scanner is never treated as clean.
     *
     * @return array{status:string,engine:?string,scanned_at:?string,error_code:?string}
     */
    public function scan(string $absolutePath): array
    {
        $binary = trim((string) config('farast.security.clamscan_binary', ''));
        if ($binary === '') {
            return ['status' => 'not_configured', 'engine' => null, 'scanned_at' => null, 'error_code' => 'clamav_not_configured'];
        }

        if ($absolutePath === '' || ! is_file($absolutePath) || ! is_readable($absolutePath)) {
            return ['status' => 'error', 'engine' => 'clamav', 'scanned_at' => now()->toISOString(), 'error_code' => 'clamav_source_unreadable'];
        }

        try {
            // Use an argument array, never a shell command, so file paths cannot inject commands.
            $process = new Process([$binary, '--no-summary', $absolutePath]);
            $process->setTimeout(max(1, (int) config('farast.security.clamscan_timeout', 600)));
            $process->run();

            $output = trim($process->getOutput()."\n".$process->getErrorOutput());
            $exitCode = $process->getExitCode();
            if ($exitCode === 0 && preg_match('/:\\s*OK(?:\\s|$)/m', $output) === 1) {
                return ['status' => 'clean', 'engine' => 'clamav', 'scanned_at' => now()->toISOString(), 'error_code' => null];
            }

            if ($exitCode === 1 && stripos($output, 'FOUND') !== false) {
                return ['status' => 'infected', 'engine' => 'clamav', 'scanned_at' => now()->toISOString(), 'error_code' => 'clamav_malware_detected'];
            }

            return ['status' => 'error', 'engine' => 'clamav', 'scanned_at' => now()->toISOString(), 'error_code' => 'clamav_scan_failed'];
        } catch (Throwable) {
            return ['status' => 'error', 'engine' => 'clamav', 'scanned_at' => now()->toISOString(), 'error_code' => 'clamav_execution_failed'];
        }
    }
}
