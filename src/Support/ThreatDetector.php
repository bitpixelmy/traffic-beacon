<?php

namespace Bitpixel\TrafficBeacon\Support;

use Illuminate\Http\Request;

/**
 * Tells whether a single request is an attack, from its address, query string and a few
 * headers. The request's body is never looked at.
 *
 * The patterns are deliberately narrow: each is something no ordinary visitor opens, even on
 * a site that moved from WordPress or plain PHP and still gets visits to its old addresses.
 */
final class ThreatDetector
{
    /** The most of an address or header that is looked at, so a huge one costs nothing. */
    private const int LONGEST = 4096;

    /**
     * Attacks in the address, query string, user agent or referrer.
     *
     * @var array<string, string>
     */
    private const array INJECTIONS = [
        'jndi' => '/\$\{(?:jndi|\$\{|[a-z]+:-)/i',
        'sql' => '/\bunion\b[\s\/*!+()]+(?:all\b[\s\/*!+()]+)?select\b[^a-z]*(?:null|\d|[\'"@(,]|[a-z_]+\s*[,(]|[a-z_, ]+\bfrom\b)|\binformation_schema\b|[\'"]\s*(?:or|and)\s+[\'"(]+\w*[\'"]?\s*=|\b(?:or|and)\s+(\d+)\s*=\s*\1\b|\b(?:sleep|benchmark|pg_sleep|extractvalue|updatexml)\s*\(\s*[\d\'"(]|\bwaitfor\s+delay\b|;\s*(?:drop|insert|delete|update)\s+(?:table|into|from)\b/i',
        'script' => '/<\s*(?:script|iframe|svg|img|body|object)\b[^>]*(?:>|\bon\w+\s*=)|\bjavascript\s*:\s*\w+\s*[(.]/i',
        'traversal' => '/(?:\.\.[\/\\\\]){2,}|\/etc\/(?:passwd|shadow|hosts)\b|\bwin\.ini\b|\/proc\/self\//i',
        'code' => '/\b(?:php|phar|expect|data):\/\/(?:input|filter|\w)|<\?php|\b(?:base64_decode|shell_exec|passthru|call_user_func(?:_array)?)\s*(?:\(|&)|\binvokefunction\b|\ballow_url_include\b/i',
    ];

    /**
     * Files and tools attackers look for, that a Laravel site has no page for.
     *
     * @var array<string, string>
     */
    private const array PROBES = [
        'secrets' => '#/\.(?:env|git|svn|hg|aws|ssh|docker|vscode|idea|npmrc|htpasswd|htaccess|ds_store)(?:$|[/._-])|/(?:id_rsa|credentials\.json|docker-compose\.ya?ml|config\.php\.(?:bak|old|save))$#i',
        'wordpress' => '#/(?:wp-login\.php|wp-admin(?:/|$)|wp-config|xmlrpc\.php|wlwmanifest\.xml|wp-json/wp/v2/users)#i',
        'database' => '#/(?:phpmyadmin|pma|myadmin|mysqladmin|dbadmin)(?:/|$)|/adminer(?:-[\d.]+)?\.php$|\.sql(?:\.(?:gz|zip|bz2))?$|/(?:backup|dump|database|db)\.(?:zip|tar|tar\.gz|tgz|rar|7z|bak)$#i',
        'shell' => '#/(?:eval-stdin|phpinfo|shell|webshell|c99|r57|wso|alfa|b374k|cmd)\.php$|/_ignition/execute-solution|/vendor/phpunit/|/cgi-bin/#i',
        'server' => '#/(?:server-status|actuator(?:/|$)|solr/admin|manager/html|boaform|hnap1)#i',
    ];

    /** Attack tools that name themselves. */
    private const string TOOLS = '/\b(sqlmap|nikto|nuclei|masscan|zgrab|nmap|wpscan|acunetix|nessus|openvas|dirbuster|gobuster|feroxbuster|wfuzz|ffuf|hydra|havij|w3af|jaeles|commix)\b|(fuzz faster u fool)/i';

    /**
     * @return array{type: 'injection'|'probe'|'tool', rule: string}|null
     */
    public function detect(Request $request): ?array
    {
        $path = $this->decoded($request->getPathInfo());
        $userAgent = substr((string) $request->userAgent(), 0, self::LONGEST);
        $haystack = implode("\n", [
            $path,
            $this->decoded((string) $request->server->get('QUERY_STRING')),
            $userAgent,
            $this->decoded((string) $request->headers->get('referer')),
        ]);

        foreach (self::INJECTIONS as $rule => $pattern) {
            if (preg_match($pattern, $haystack) === 1) {
                return ['type' => 'injection', 'rule' => $rule];
            }
        }

        if (! $this->isOwnPage($request)) {
            foreach (self::PROBES as $rule => $pattern) {
                if (preg_match($pattern, $path) === 1) {
                    return ['type' => 'probe', 'rule' => $rule];
                }
            }
        }

        if (preg_match(self::TOOLS, $userAgent, $match) === 1) {
            return ['type' => 'tool', 'rule' => ($match[2] ?? '') !== '' ? 'ffuf' : strtolower($match[1])];
        }

        return null;
    }

    /**
     * Whether the site itself has this very page. A route with a parameter, such as a
     * single-page app's catch-all, says nothing: it matches anything.
     */
    private function isOwnPage(Request $request): bool
    {
        $uri = $request->route()?->uri();

        return is_string($uri) && ! str_contains($uri, '{');
    }

    /**
     * Decoded twice, since attacks are often encoded twice to slip past a check like this.
     */
    private function decoded(string $text): string
    {
        return urldecode(urldecode(substr($text, 0, self::LONGEST)));
    }
}
