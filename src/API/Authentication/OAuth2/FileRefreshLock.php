<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FileRefreshLock.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\API\Authentication\OAuth2;

use APIToolkit\Contracts\Interfaces\API\TokenRefreshLockInterface;
use RuntimeException;

/**
 * Refresh lock for processes on one host, the counterpart to FileTokenStore.
 *
 * Uses flock() on a file of its own: the token file itself is replaced on
 * every save, so a lock on it would guard a file that no longer exists. The
 * operating system releases the lock when a process dies.
 */
class FileRefreshLock implements TokenRefreshLockInterface {
    protected string $path;

    /** @param string $path Lock file, e.g. the path of the token file plus ".lock" */
    public function __construct(string $path) {
        if ($path === '') {
            throw new RuntimeException('Refresh lock path must not be empty');
        }
        $this->path = $path;
    }

    public function synchronize(callable $refresh): mixed {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create refresh lock directory: {$dir}");
        }

        $handle = @fopen($this->path, 'c');
        if ($handle === false) {
            throw new RuntimeException("Cannot open refresh lock file: {$this->path}");
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException("Cannot acquire refresh lock: {$this->path}");
            }

            return $refresh();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
