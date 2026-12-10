<?php

namespace GlpiPlugin\Maxinventory;

require_once __DIR__.'/PhotoProgress.php';

final class Max
{
    private const API = 'https://platform-api2.max.ru';

    public function __construct(private string $token, private string $ca)
    {
    }

    public function call(string $path, array $query = [], ?array $message = null, ?string $method = null, ?int $timeout = null): array
    {
        $curl = $this->connection(self::API . $path . '?' . http_build_query($query));
        if($timeout!==null){
            curl_setopt($curl,CURLOPT_TIMEOUT,$timeout);
            curl_setopt($curl,CURLOPT_CONNECTTIMEOUT,min(2,$timeout));
        }
        $headers = ['Authorization: ' . $this->token];
        if ($message !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($message, JSON_THROW_ON_ERROR));
        }
        if ($method !== null) {
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
        }
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
        $result = json_decode($this->receive($curl, 4_000_000, $path), true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($result) || ($result['success'] ?? true) === false) {
            throw new \RuntimeException('MAX API returned an unsuccessful response');
        }
        return $result;
    }

    public function photo(string $url): string
    {
        PhotoProgress::tick('Загрузка фотографии');
        $parts = parse_url($url);
        $host = $parts['host'] ?? '';
        if (($parts['scheme'] ?? '') !== 'https'
            || !preg_match('/\A[a-z\d](?:[a-z\d.-]*[a-z\d])?\z/i', $host)
            || isset($parts['user']) || isset($parts['pass'])
            || ($parts['port'] ?? 443) !== 443
        ) {
            throw new \DomainException('Некорректная ссылка на фото.');
        }

        // Pin a public address and disable redirects/proxies for attachment downloads.
        $addresses = gethostbynamel($host) ?: [];
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                $curl = $this->connection($url);
                curl_setopt_array($curl, [
                    CURLOPT_RESOLVE => ["$host:443:$address"],
                    CURLOPT_PROXY => '',
                    CURLOPT_TIMEOUT => 15,
                ]);
                $cancelled=null;
                curl_setopt($curl,CURLOPT_NOPROGRESS,false);
                curl_setopt($curl,CURLOPT_XFERINFOFUNCTION,static function()use(&$cancelled):int{
                    try{PhotoProgress::tick('Загрузка фотографии');}
                    catch(\Throwable $e){$cancelled=$e;return 1;}
                    return 0;
                });
                try{$bytes = $this->receive($curl, 8_000_000);}
                finally{if($cancelled!==null){throw $cancelled;}}
                PhotoProgress::tick('Подготовка фотографии');
                $size = @getimagesizefromstring($bytes);
                if (!$size || !in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
                    || $size[0] * $size[1] > 12_000_000
                ) {
                    throw new \DomainException('Пришлите фото JPEG, PNG или WebP размером до 12 Мп.');
                }
                return $bytes;
            }
        }
        throw new \DomainException('Адрес фото недоступен.');
    }

    private function connection(string $url): \CurlHandle
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CAINFO => $this->ca,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 40,
        ]);
        return $curl;
    }

    private function receive(\CurlHandle $curl, int $limit, string $method = ''): string
    {
        $body = '';
        curl_setopt($curl, CURLOPT_WRITEFUNCTION, static function ($handle, string $chunk) use (&$body, $limit): int {
            if (strlen($body) + strlen($chunk) > $limit) {
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        });
        $ok = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($method === '' && curl_errno($curl) === CURLE_WRITE_ERROR) {
            throw new \DomainException('Фото превышает лимит 8 МБ.');
        }
        if (!$ok || $status < 200 || $status >= 300) {
            $error = $method !== '' ? json_decode($body, true) : null;
            $code = $error['code'] ?? '';
            $detail = $method === '' ? '' : ' ' . $method;
            if (is_string($code) && preg_match('/\A[a-zA-Z0-9_.-]{1,80}\z/', $code)) {
                $detail .= ' ' . $code;
            }
            if ($status === 400 && is_string($error['message'] ?? null)) {
                $message = str_replace($this->token, '[redacted]', $error['message']);
                $message = preg_replace('~https?://[^\s]+~i', '[url]', $message);
                $detail .= ' ' . mb_substr(str_replace(["\r", "\n"], ' ', $message), 0, 180);
            }
            throw new \RuntimeException(sprintf('MAX HTTPS: HTTP %d, cURL %d%s', $status, curl_errno($curl), $detail));
        }
        return $body;
    }
}
