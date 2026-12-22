<?php

declare(strict_types=1);

namespace Ruhrcoder\RcAiDiscovery\Tests\Unit\Subscriber;

use PHPUnit\Framework\TestCase;
use Ruhrcoder\RcAiDiscovery\Service\Robots\AiCrawlerCatalog;
use Ruhrcoder\RcAiDiscovery\Service\Robots\AiRulesConfigProvider;
use Ruhrcoder\RcAiDiscovery\Service\Robots\HostSalesChannelResolver;
use Ruhrcoder\RcAiDiscovery\Subscriber\RobotsAiRulesSubscriber;
use Shopware\Core\Framework\Context;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Page\Robots\Parser\ParsedRobots;
use Shopware\Storefront\Page\Robots\RobotsPage;
use Shopware\Storefront\Page\Robots\RobotsPageLoadedEvent;
use Shopware\Storefront\Page\Robots\Struct\DomainRuleCollection;
use Shopware\Storefront\Page\Robots\Struct\DomainRuleStruct;
use Shopware\Storefront\Page\Robots\Struct\RobotsDirective;
use Shopware\Storefront\Page\Robots\Struct\RobotsDirectiveType;
use Shopware\Storefront\Page\Robots\Struct\RobotsUserAgentBlock;
use Symfony\Component\HttpFoundation\Request;

/**
 * Prüft, welche KI-Crawler-Blöcke das Plugin in die robots.txt schreibt. Ein Fehler hier sperrt im
 * schlimmsten Fall Suchcrawler aus, überschreibt eine im Shop gepflegte Regel oder schickt die
 * KI-Crawler als einzige in alle Filter- und Sortieradressen, weil ihr eigener Block den
 * Sammelblock samt dessen Schutzregeln ersetzt.
 */
final class RobotsAiRulesSubscriberTest extends TestCase
{
    private const SALES_CHANNEL_ID = 'sales-channel-id';

    public function testWritesNothingWhileSwitchedOff(): void
    {
        $page = $this->page();

        $this->subscriber(['aiRulesEnabled' => false])->onRobotsPageLoaded($this->event($page));

        self::assertSame([], $page->getGlobalUserAgentBlocks());
    }

    /**
     * Die sechs erwarteten Zeilen sind die Vorgaberegeln der Kern-Vorlage `robots.txt.twig` (6.7.15.0) in
     * derselben Reihenfolge. Ändert der Kern sie, gehört diese Liste mitgezogen.
     */
    public function testAllowedGroupMirrorsCoreDefaultRules(): void
    {
        $page = $this->page();

        $this->subscriber($this->enabled())->onRobotsPageLoaded($this->event($page));

        $block = $this->blockFor($page, 'PerplexityBot');
        self::assertNotNull($block);
        self::assertSame(
            ['Allow: /', 'Disallow: /*?', 'Allow: /*referringSalesChannel=', 'Allow: /*theme/', 'Allow: /media/*?ts=', 'Allow: /thumbnail/*?ts='],
            array_map(static fn (RobotsDirective $d): string => $d->render(), $block->directives),
            'Ein eigener Block ersetzt den Sammelblock — die Core-Schutzregeln müssen mitkommen.'
        );
    }

    /**
     * Was: Im Regelfeld des Shops stehen Sperren für `*` (wie auf Live: Konto, Kasse, Widgets).
     * Warum: Ein eigener Block ersetzt den Sammelblock; ohne die Zeilen wären diese Pfade für die KI-Crawler offen.
     * Erwartet: Jeder freigegebene KI-Block trägt nach den Kern-Vorgaben die Zeilen des Shops, gesperrte Blöcke nicht.
     */
    public function testAllowedBlocksCarryTheShopRulesForTheCatchAllGroup(): void
    {
        $page = $this->page([], [
            new RobotsDirective(RobotsDirectiveType::DISALLOW, '/account/'),
            new RobotsDirective(RobotsDirectiveType::DISALLOW, '/checkout/'),
            new RobotsDirective(RobotsDirectiveType::ALLOW, '/widgets/cms/'),
        ]);

        $this->subscriber($this->enabled(['aiRulesTraining' => 'block']))->onRobotsPageLoaded($this->event($page));

        $lines = static fn (?RobotsUserAgentBlock $b): array => array_map(
            static fn (RobotsDirective $d): string => $d->render(),
            null === $b ? [] : $b->directives
        );
        self::assertSame(
            ['Allow: /', 'Disallow: /*?', 'Allow: /*referringSalesChannel=', 'Allow: /*theme/', 'Allow: /media/*?ts=',
                'Allow: /thumbnail/*?ts=', 'Disallow: /account/', 'Disallow: /checkout/', 'Allow: /widgets/cms/'],
            $lines($this->blockFor($page, 'OAI-SearchBot'))
        );
        self::assertContains('Disallow: /account/', $lines($this->blockFor($page, 'ChatGPT-User')));
        self::assertSame(['Disallow: /'], $lines($this->blockFor($page, 'GPTBot')));
    }

    /**
     * Was: Der Betreiber hat einen ausdrücklichen Block `User-agent: *` mit Crawl-delay und einer Sperre.
     * Erwartet: Die Sperre kommt in die KI-Blöcke, Crawl-delay nicht; doppelte Kern-Zeilen erscheinen nur einmal.
     */
    public function testExplicitCatchAllBlockContributesOnlyAllowAndDisallow(): void
    {
        $page = $this->page([new RobotsUserAgentBlock('*', [
            new RobotsDirective(RobotsDirectiveType::CRAWL_DELAY, '5'),
            new RobotsDirective(RobotsDirectiveType::DISALLOW, '/navigation/'),
            new RobotsDirective(RobotsDirectiveType::DISALLOW, '/*?'),
        ])]);

        $this->subscriber($this->enabled())->onRobotsPageLoaded($this->event($page));

        $block = $this->blockFor($page, 'PerplexityBot');
        self::assertNotNull($block);
        $lines = array_map(static fn (RobotsDirective $d): string => $d->render(), $block->directives);
        self::assertContains('Disallow: /navigation/', $lines);
        self::assertNotContains('Crawl-delay: 5', $lines);
        self::assertCount(1, array_keys($lines, 'Disallow: /*?', true));
    }

    /**
     * Was: echter Abruf von /robots.txt, ohne Verkaufskanal an der Anfrage; für den Host ist ein Kanal
     *      hinterlegt, und dort sind die KI-Regeln eingeschaltet, global nicht.
     * Warum: Ohne Suche über den Hostnamen käme die Einstellung je Kanal nie an.
     * Erwartet: Die Blöcke stehen da; der Kanal kommt über den Hostnamen.
     */
    public function testChannelIsResolvedFromTheHostWhenTheRequestHasNone(): void
    {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('getBool')->willReturnCallback(
            static fn (string $key, ?string $salesChannelId = null): bool => $salesChannelId === 'kanal-host'
        );
        $systemConfig->method('getString')->willReturnCallback(
            static fn (string $key, ?string $salesChannelId = null): string => $salesChannelId === 'kanal-host' ? 'allow' : ''
        );
        $resolver = $this->createMock(HostSalesChannelResolver::class);
        $resolver->expects(self::once())->method('resolve')->with('www.beispiel-shop.de')->willReturn('kanal-host');

        $page = $this->page();
        $request = new Request();
        $request->server->set('HTTP_HOST', 'www.beispiel-shop.de');
        (new RobotsAiRulesSubscriber(new AiCrawlerCatalog(), new AiRulesConfigProvider($systemConfig), $resolver))
            ->onRobotsPageLoaded(new RobotsPageLoadedEvent($page, Context::createDefaultContext(), $request));

        self::assertNotNull($this->blockFor($page, 'PerplexityBot'));
    }

    public function testBlockedGroupWritesDisallowOnly(): void
    {
        $page = $this->page();

        $this->subscriber($this->enabled(['aiRulesTraining' => 'block']))->onRobotsPageLoaded($this->event($page));

        $block = $this->blockFor($page, 'GPTBot');
        self::assertNotNull($block);
        self::assertSame(['Disallow: /'], array_map(static fn (RobotsDirective $d): string => $d->render(), $block->directives));
    }

    public function testGroupsAreConfiguredIndependently(): void
    {
        $page = $this->page();

        $this->subscriber($this->enabled(['aiRulesTraining' => 'block']))->onRobotsPageLoaded($this->event($page));

        // Nur Training ist gesperrt; Suche und Abruf behalten ihre Freigabe.
        self::assertSame(['Disallow: /'], $this->rendered($page, 'ClaudeBot'));
        self::assertContains('Allow: /', $this->rendered($page, 'OAI-SearchBot'));
        self::assertContains('Allow: /', $this->rendered($page, 'ChatGPT-User'));
    }

    public function testExistingBlockIsNotDuplicatedOrOverwritten(): void
    {
        $existing = new RobotsUserAgentBlock('GPTBot', [new RobotsDirective(RobotsDirectiveType::DISALLOW, '/intern')]);
        $page = $this->page([$existing]);

        $this->subscriber($this->enabled())->onRobotsPageLoaded($this->event($page));

        $gptBlocks = array_filter(
            $page->getGlobalUserAgentBlocks(),
            static fn (RobotsUserAgentBlock $block): bool => $block->userAgent === 'GPTBot'
        );
        self::assertCount(1, $gptBlocks, 'Eine im Shop gepflegte Regel darf nicht dupliziert werden.');
        self::assertSame(['Disallow: /intern'], $this->rendered($page, 'GPTBot'));
    }

    public function testExistingBlockMatchIsCaseInsensitive(): void
    {
        // Crawler werten den User-agent ohne Groß- und Kleinschreibung aus; ein zweiter Block
        // „GPTBot" neben „gptbot" wäre für sie dieselbe Gruppe doppelt.
        $page = $this->page([new RobotsUserAgentBlock('gptbot', [new RobotsDirective(RobotsDirectiveType::DISALLOW, '/')])]);

        $this->subscriber($this->enabled())->onRobotsPageLoaded($this->event($page));

        self::assertCount(
            0,
            array_filter($page->getGlobalUserAgentBlocks(), static fn (RobotsUserAgentBlock $b): bool => $b->userAgent === 'GPTBot')
        );
    }

    public function testCheckOnlyCrawlersNeverGetARule(): void
    {
        $page = $this->page();

        $this->subscriber($this->enabled())->onRobotsPageLoaded($this->event($page));

        self::assertNull($this->blockFor($page, 'Bingbot'), 'Bingbot trägt auch die klassische Bing-Suche.');
        self::assertNull($this->blockFor($page, 'anthropic-ai'), 'Abgelöste Tokens bekommen keine neue Regel.');
    }

    public function testEveryWritableCatalogEntryGetsExactlyOneBlock(): void
    {
        $page = $this->page();
        $catalog = new AiCrawlerCatalog();

        $this->subscriber($this->enabled())->onRobotsPageLoaded($this->event($page));

        $expected = 0;
        foreach ([AiCrawlerCatalog::GROUP_SEARCH, AiCrawlerCatalog::GROUP_FETCH, AiCrawlerCatalog::GROUP_TRAINING] as $group) {
            $expected += \count($catalog->writableOfGroup($group));
        }

        self::assertCount($expected, $page->getGlobalUserAgentBlocks());
    }

    /**
     * Fehlende Schlüssel liefern `false` und `''`. Das schaltet die Regeln ab und gilt bei den
     * Gruppen als „erlauben", wie es der `AiRulesConfigProvider` für leere Werte festlegt.
     *
     * @param array<string, bool|string> $config
     */
    private function subscriber(array $config): RobotsAiRulesSubscriber
    {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('getBool')->willReturnCallback(
            static fn (string $key): bool => (bool) ($config[self::shortKey($key)] ?? false)
        );
        $systemConfig->method('getString')->willReturnCallback(
            static fn (string $key): string => (string) ($config[self::shortKey($key)] ?? '')
        );

        return new RobotsAiRulesSubscriber(
            new AiCrawlerCatalog(),
            new AiRulesConfigProvider($systemConfig),
            $this->createMock(HostSalesChannelResolver::class),
        );
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, bool|string>
     */
    private function enabled(array $overrides = []): array
    {
        return array_merge([
            'aiRulesEnabled' => true,
            'aiRulesSearch' => 'allow',
            'aiRulesFetch' => 'allow',
            'aiRulesTraining' => 'allow',
        ], $overrides);
    }

    private static function shortKey(string $configKey): string
    {
        $parts = explode('.', $configKey);

        return end($parts);
    }

    /**
     * @param list<RobotsUserAgentBlock> $blocks
     */
    /**
     * @param list<RobotsUserAgentBlock> $blocks
     * @param list<RobotsDirective>      $shopRules Zeilen des Regelfelds ohne eigenen User-agent
     */
    private function page(array $blocks = [], array $shopRules = []): RobotsPage
    {
        $page = new RobotsPage();
        $page->setGlobalUserAgentBlocks($blocks);
        $rules = new DomainRuleCollection();
        if ($shopRules !== []) {
            $rules->add(new DomainRuleStruct(new ParsedRobots([], $shopRules), ''));
        }
        $page->setDomainRules($rules);

        return $page;
    }

    private function event(RobotsPage $page): RobotsPageLoadedEvent
    {
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, self::SALES_CHANNEL_ID);

        return new RobotsPageLoadedEvent($page, Context::createDefaultContext(), $request);
    }

    private function blockFor(RobotsPage $page, string $userAgent): ?RobotsUserAgentBlock
    {
        foreach ($page->getGlobalUserAgentBlocks() as $block) {
            if ($block->userAgent === $userAgent) {
                return $block;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function rendered(RobotsPage $page, string $userAgent): array
    {
        $block = $this->blockFor($page, $userAgent);
        self::assertNotNull($block);

        return array_map(static fn (RobotsDirective $d): string => $d->render(), $block->directives);
    }
}
