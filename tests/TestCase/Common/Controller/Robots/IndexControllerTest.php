<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Common\Controller\Robots;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class IndexControllerTest extends WebTestCase
{
    #[DataProvider('dataProvider')]
    public function testRobots(
        string $method,
        int $expectedStatus,
        callable $afterCallback,
    ): void {
        $client = static::createClient();

        $client->request($method, '/robots.txt');

        static::assertResponseStatusCodeSame($expectedStatus);
        $afterCallback($client);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        yield 'anonymous gets rules and absolute sitemap url' => [
            'method' => 'GET',
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                static::assertStringStartsWith(
                    'text/plain',
                    (string) $client->getResponse()->headers->get('Content-Type'),
                );
                $content = (string) $client->getResponse()->getContent();
                static::assertStringContainsString("User-agent: *\n", $content);
                foreach (['/player', '/my/', '/moderator', '/api/', '/connect/'] as $path) {
                    static::assertStringContainsString('Disallow: ' . $path . "\n", $content);
                }
                static::assertStringContainsString("Sitemap: http://localhost/sitemap.xml\n", $content);
                // Public sections must stay crawlable.
                static::assertStringNotContainsString("Disallow: /\n", $content);
                static::assertStringNotContainsString('Disallow: /tournaments', $content);
            },
        ];
        yield 'robots POST not allowed' => [
            'method' => 'POST',
            'expectedStatus' => 405,
            'afterCallback' => static function () {
            },
        ];
    }
}
