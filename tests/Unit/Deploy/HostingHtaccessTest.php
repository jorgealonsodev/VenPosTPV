<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\Deploy;

use PHPUnit\Framework\TestCase;

/**
 * Pentest 2026-12-04 #1, #4 and #5: the hosting .htaccess files the package ships
 * (bin/build-hosting.sh copies them) force HTTPS, send HSTS and keep Apache's own
 * error pages from naming the server.
 */
final class HostingHtaccessTest extends TestCase
{
    private static function file(string $name): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 3) . '/deploy/hosting/' . $name);
    }

    public function testPlainHttpIsRedirectedToHttpsUnlessAProxyAlreadyTerminatedTls(): void
    {
        $public = self::file('public.htaccess');

        foreach ([
            'RewriteCond %{HTTPS} !=on',
            'RewriteCond %{HTTP:X-Forwarded-Proto} !https [NC]',
            'RewriteCond %{THE_REQUEST} !\s/\.well-known/',
            // The request line, not REQUEST_URI: the root .htaccess rewrote that to public/.
            'RewriteCond %{THE_REQUEST} ^\S+\s+(/[^?\s]*)', // the query string is appended by Apache
            'RewriteRule ^ https://%{HTTP_HOST}%1 [R=301,NE,L]',
        ] as $line) {
            self::assertStringContainsString($line, $public);
        }
        self::assertLessThan(strpos($public, 'RewriteRule ^ index.php'), strpos($public, 'R=301'), 'before the front controller');
    }

    public function testEveryResponseSendsHsts(): void
    {
        self::assertStringContainsString('Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"', self::file('public.htaccess'));
    }

    public function testApacheErrorPagesDoNotNameTheServer(): void
    {
        foreach (['root.htaccess', 'public.htaccess'] as $name) {
            $file = self::file($name);
            self::assertStringContainsString('ServerSignature Off', $file, $name);
            self::assertStringContainsString('ErrorDocument 403 "Forbidden"', $file, $name);
        }
        self::assertStringStartsWith('# VenPosTPV: forward-to-public', self::file('root.htaccess'), 'the installer checks the first line');
    }
}
