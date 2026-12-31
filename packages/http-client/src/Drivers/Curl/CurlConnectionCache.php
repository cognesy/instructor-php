<?php declare(strict_types=1);

namespace Cognesy\Http\Drivers\Curl;

use CurlShareHandle;

/**
 * CurlConnectionCache - Connection Reuse
 *
 * Live connections, DNS answers and TLS sessions shared by every handle one driver
 * creates. curl ties these to the handle that opened them, and the driver uses a new
 * handle per request, so without sharing every request repeats the TCP and TLS
 * handshakes.
 *
 * A forked child inherits its parent's open sockets and must not send on them, so the
 * cache is rebuilt when the process id changes.
 */
final class CurlConnectionCache
{
    /** Names, because a constant is undefined when libcurl is too old to share that data. */
    private const SHARED_DATA = [
        'CURL_LOCK_DATA_DNS',
        'CURL_LOCK_DATA_SSL_SESSION',
        'CURL_LOCK_DATA_CONNECT',
    ];

    private ?CurlShareHandle $share = null;
    private int|false $ownerProcessId = false;

    public function attachTo(CurlHandle $handle): void {
        $handle->setOption(CURLOPT_SHARE, $this->shareForCurrentProcess());
    }

    // INTERNAL /////////////////////////////////////////////////////////////

    private function shareForCurrentProcess(): CurlShareHandle {
        $processId = getmypid();
        if ($this->share !== null && $this->ownerProcessId === $processId) {
            return $this->share;
        }

        $this->ownerProcessId = $processId;
        return $this->share = $this->createShare();
    }

    private function createShare(): CurlShareHandle {
        $share = curl_share_init();
        foreach (array_filter(self::SHARED_DATA, defined(...)) as $name) {
            curl_share_setopt($share, CURLSHOPT_SHARE, constant($name));
        }

        return $share;
    }
}
