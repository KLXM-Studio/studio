<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase;

use Klxm\ConsentKitBase\Port\Context;
use Klxm\ConsentKitBase\Port\EmbedRewriter;
use Klxm\ConsentKitBase\Port\HtmlSanitizer;
use Klxm\ConsentKitBase\Port\Links;
use Klxm\ConsentKitBase\Port\Store;
use Klxm\ConsentKitBase\Port\Texts;
use Klxm\ConsentKitBase\Port\Theme;
use LogicException;

/**
 * The host (KLXM Studio, REDAXO 6, …) registers its implementations once while booting:
 *
 *     Ports::register(new MyStore(), new MyTexts(), new MyLinks(), new MyContext(), new MyTheme(), new MySanitizer(), new MyEmbeds());
 */
final class Ports
{
    /** Version of the core (hosts can check the major version) */
    public const VERSION = '2.0.0-beta.4';

    private static ?Store $store = null;
    private static ?Texts $texts = null;
    private static ?Links $links = null;
    private static ?Context $context = null;
    private static ?Theme $theme = null;
    private static ?HtmlSanitizer $sanitizer = null;
    private static ?EmbedRewriter $embeds = null;

    public static function register(Store $store, Texts $texts, Links $links, Context $context, Theme $theme, HtmlSanitizer $sanitizer, EmbedRewriter $embeds): void
    {
        self::$store = $store;
        self::$texts = $texts;
        self::$links = $links;
        self::$context = $context;
        self::$theme = $theme;
        self::$sanitizer = $sanitizer;
        self::$embeds = $embeds;
        Consent::flush();
    }

    public static function registered(): bool
    {
        return null !== self::$store;
    }

    public static function store(): Store
    {
        return self::$store ?? throw new LogicException('consent_kit_base: no ports registered (Ports::register).');
    }

    public static function texts(): Texts
    {
        return self::$texts ?? throw new LogicException('consent_kit_base: no ports registered (Ports::register).');
    }

    public static function links(): Links
    {
        return self::$links ?? throw new LogicException('consent_kit_base: no ports registered (Ports::register).');
    }

    public static function context(): Context
    {
        return self::$context ?? throw new LogicException('consent_kit_base: no ports registered (Ports::register).');
    }

    public static function theme(): Theme
    {
        return self::$theme ?? throw new LogicException('consent_kit_base: no ports registered (Ports::register).');
    }

    public static function sanitizer(): HtmlSanitizer
    {
        return self::$sanitizer ?? throw new LogicException('consent_kit_base: no ports registered (Ports::register).');
    }

    public static function embeds(): EmbedRewriter
    {
        return self::$embeds ?? throw new LogicException('consent_kit_base: no ports registered (Ports::register).');
    }
}
