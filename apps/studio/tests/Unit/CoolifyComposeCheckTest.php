<?php

use Symfony\Component\Process\Process;

function checkCompose(string $yaml): int
{
    $path = tempnam(sys_get_temp_dir(), 'compose');
    file_put_contents($path, $yaml);

    return (new Process([PHP_BINARY, dirname(__DIR__, 4).'/docker/app/check-coolify-compose.php', $path]))->run();
}

$api = fn (string $gallery) => <<<YAML
services:
  api:
    environment:
      SERVICE_FQDN_API_8080:
      APP_SURFACE: api
      APP_URL: \${SERVICE_FQDN_API}
      MAIL_URL: \${MAIL_URL}
{$gallery}
YAML;

it('fails a mail-sending service without GALLERY_URL', function () use ($api) {
    expect(checkCompose($api('')))->toBe(1)
        ->and(checkCompose($api('      GALLERY_URL: http://localhost:4321')))->toBe(1)
        ->and(checkCompose($api('      GALLERY_URL: ${SERVICE_URL_GALLERY}')))->toBe(0);
});
