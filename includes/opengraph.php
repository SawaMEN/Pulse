<?php
declare(strict_types=1);

/**
 * Проверка URL и его DNS-IP против SSRF (блокирует localhost, 10/8, 172.16/12, 192.168/16, link-local и IPv6 private).
 */
function og_is_safe_public_url(string $url): bool
{
    $parts = parse_url($url);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = strtolower((string)($parts['host'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || $host === '' || $host === 'localhost') {
        return false;
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return (bool)filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }
    $ips = @gethostbynamel($host);
    if (!$ips) {
        return false;
    }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
    }
    return true;
}

function og_extract_first_url(string $text): ?string
{
    if (preg_match('~https?://[^\s<>"\']+~i', $text, $m)) {
        $url = rtrim($m[0], '.,;:!?)]');
        return filter_var($url, FILTER_VALIDATE_URL) ? mb_substr($url, 0, 500, 'UTF-8') : null;
    }
    return null;
}

/**
 * Загружает и кэширует OpenGraph-метаданные для внешней ссылки (в БД link_previews).
 */
function og_fetch_and_cache(PDO $pdo, string $url): ?array
{
    $hash = hash('sha256', $url);
    $stmt = $pdo->prepare('SELECT url, title, description, image, site_name FROM link_previews WHERE url_hash = ? LIMIT 1');
    $stmt->execute([$hash]);
    if ($existing = $stmt->fetch()) {
        return $existing['title'] !== '' ? $existing : null;
    }

    // HTTPS only. Resolve once, pin one public IPv4, reject redirects and proxies.
    if (!function_exists('curl_init') || strlen($url)>500 ||
        !preg_match('~^https://([a-z0-9.-]+)(?:[/?#]|$)~iD',$url,$m)) return null;
    $host = strtolower($m[1]);
    if (!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) ||
        !preg_match('/\.[a-z]{2,}$/D',$host)) return null;
    $ips = @gethostbynamel($host);
    if (!$ips) return null;
    foreach ($ips as $ip) {
        if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE)) return null;
    }
    $html='';
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_PROXY=>'', CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_RESOLVE=>["{$host}:443:".$ips[0]], CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,
        CURLOPT_TIMEOUT_MS=>2500, CURLOPT_CONNECTTIMEOUT_MS=>1200,
        CURLOPT_USERAGENT=>'PulsePreview/9.1',
        CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk) use (&$html): int {
            $html.=substr($chunk,0,65536-strlen($html));
            return strlen($html)>=65536 ? 0 : strlen($chunk);
        },
    ]);
    $ok=curl_exec($ch);
    if ((!$ok && strlen($html)<65536) || curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==200 ||
        curl_getinfo($ch,CURLINFO_PRIMARY_IP)!==$ips[0] ||
        !str_starts_with(strtolower((string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE)),'text/html')) return null;
    $fields=[];
    preg_match_all('~<meta\b[^>]{1,2048}>~i',$html,$tags);
    foreach ($tags[0] as $tag) {
        if (preg_match('~\b(?:property|name)=["\x27]og:(title|description|site_name)["\x27]~i',$tag,$key)
            && preg_match('~\bcontent=(["\x27])(.*?)\1~is',$tag,$val)) $fields[strtolower($key[1])]=$val[2];
    }
    preg_match('~<title[^>]*>(.*?)</title>~is',$html,$fallback);
    $clean=static fn(string $s,int $n)=>mb_substr(trim(strip_tags(html_entity_decode(mb_scrub($s),ENT_QUOTES|ENT_HTML5))),0,$n);
    $title=$clean($fields['title']??$fallback[1]??'',190);
    $description=$clean($fields['description']??'',320);
    $site_name=$clean($fields['site_name']??$host,90);
    $image=null;
    $pdo->prepare('INSERT IGNORE INTO link_previews (url_hash,url,title,description,image,site_name) VALUES (?,?,?,?,?,?)')
        ->execute([$hash,$url,$title,$description,$image,$site_name]);
    return $title==='' ? null : compact('url','title','description','site_name','image');
}
