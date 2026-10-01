<?php

declare(strict_types=1);

/*
 * The landing page, opened in a real browser.
 *
 * Everything it can get wrong is invisible to the server, which answers 200
 * with `Welcome` whatever the page then does: a screen whose file was not built
 * leaves an empty frame, the theme button acts only in the browser, and the
 * sign-in link has to arrive at the page that explains where to sign in, since
 * nobody has an account on the platform's own address.
 *
 * Central and anonymous, so it needs no campaign: `127.0.0.1` is always a
 * central domain, as CampaignSignInPageTest explains.
 */

test('a visitor sees the app\'s screens in either theme and is led to where campaigns sign in', function (): void {
    // Waits for the screen a theme shows to be fetched and decoded, and reads
    // its width, which is 0 for an image that failed to load.
    $firstScreenLoads = fn (string $theme): string => <<<JS
        (async () => {
            const image = document.querySelector('.in-{$theme} img');
            await image.decode().catch(() => {});

            return image.offsetWidth > 0 && image.naturalWidth > 0;
        })()
        JS;

    // Reads where each element ends rather than whether the page scrolls: the
    // page clips what overflows it, so it never scrolls sideways.
    $nothingIsCutOff = <<<'JS'
        [...document.querySelectorAll('.sheet *')].every(
            (element) => element.getBoundingClientRect().right <= window.innerWidth,
        )
        JS;

    // The button names the theme it leads to. It holds both words and shows one,
    // so this reads only what is displayed.
    $themeButtonReads = <<<'JS'
        [...document.querySelectorAll('[data-test="landing-theme"] > span')]
            .filter((word) => word.offsetWidth > 0)
            .map((word) => word.textContent)
            .join()
        JS;

    $page = visit('/')->on()->mobile()->inLightMode();

    $page
        // Vue mounted, which is what makes the absences below evidence.
        ->assertSee('Campaign software that says when it doesn’t know')
        ->assertMissing('[data-test="sidebar-menu-button"]')
        ->assertScript($firstScreenLoads('light'))
        ->assertScript($nothingIsCutOff)
        ->assertScript($themeButtonReads, 'Dark mode');

    $page
        ->click('[data-test="landing-theme"]')
        ->assertScript($themeButtonReads, 'Light mode')
        ->assertScript($firstScreenLoads('dark'))
        ->assertScript("document.querySelector('.in-light img').offsetWidth", 0);

    $page
        ->click('[data-test="landing-sign-in"]')
        ->assertSee('Sign in on your campaign')
        ->assertPathIs('/campaign-sign-in')
        ->assertNoJavaScriptErrors();
});
