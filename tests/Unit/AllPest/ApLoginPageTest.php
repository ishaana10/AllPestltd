<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The sign-in page: All Pest branding, no platform tagline, a pest-control backdrop, and the developer credit. */
final class ApLoginPageTest extends TestCase
{
    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    public function testNoLowCodeTaglineAndTheDeveloperCreditIsShown(): void
    {
        $v = $this->src('views/login.php');
        $this->assertFalse(stripos($v, 'low-code') !== false, 'the platform tagline is gone');
        $this->assertTrue(str_contains($v, 'Developed by'));
        $this->assertTrue(str_contains($v, 'href="https://nuvistechnologies.com.fj"'));
        $this->assertTrue(str_contains($v, 'nuvistechnologies.com.fj</a>'));
        $this->assertTrue(str_contains($v, 'on Nuvis StudioX'));
        $this->assertTrue(str_contains($v, 'rel="noopener noreferrer"'), 'the outside link cannot reach back into the page');
    }

    public function testBackdropIsLoadedOnTheSignInPage(): void
    {
        $css = $this->src('assets/css/allpest-login.css');
        $this->assertTrue(str_contains($css, '.nu-login'));
        $this->assertTrue(str_contains($css, '.nu-login-foot'));
        $this->assertTrue(str_contains($css, 'allpest-login-bg.jpg'), 'uses the All Pest photo');
        $this->assertTrue(is_file(dirname(__DIR__, 3) . '/assets/img/allpest-login-bg.jpg'), 'the photo is in the repo');
        $this->assertTrue(filesize(dirname(__DIR__, 3) . '/assets/img/allpest-login-bg.jpg') < 600000, 'the photo is web-sized');
        $this->assertTrue(str_contains($css, 'prefers-reduced-motion: reduce'), 'motion respects the setting');
        $this->assertTrue(str_contains($this->src('index.php'), 'assets/css/allpest-login.css'));
    }

    public function testLogoFlashAndMistEffects(): void
    {
        $v = $this->src('views/login.php');
        $css = $this->src('assets/css/allpest-login.css');
        $this->assertTrue(str_contains($v, 'class="nu-logo-flash"'), 'logo is wrapped for the flash');
        $this->assertTrue(str_contains($v, '$customAppLogo') && str_contains($v, 'class="nu-custom-logo"'), 'the saved logo is still used');
        $this->assertTrue(substr_count($v, 'class="nu-mist-') === 3, 'three mist layers');
        $this->assertTrue(str_contains($css, '@keyframes nu-logo-flash') && str_contains($css, '@keyframes nu-mist-run'));
        $this->assertTrue(str_contains($css, '.nu-logo-flash::after { display: none; }'), 'flash is off for reduced motion');
    }

    public function testSignInButtonHasShimmerGlowAndPressEffects(): void
    {
        $css = $this->src('assets/css/allpest-login.css');
        $this->assertTrue(str_contains($css, '@keyframes nu-btn-shine') && str_contains($css, '@keyframes nu-btn-glow'));
        $this->assertTrue(str_contains($css, ':active'), 'press-down effect');
        $this->assertTrue(str_contains($css, 'button[type="submit"].nu-btn::after { display: none; }'), 'shimmer off for reduced motion');
    }

    public function testForgotPasswordSitsBelowTheSignInButton(): void
    {
        $v = $this->src('views/login.php');
        $btn = strpos($v, 'name="login_submit"');
        $forgot = strpos($v, 'toggleForgotView(true)');
        $this->assertTrue($btn !== false && $forgot !== false && $forgot > $btn, 'forgot link comes after the Sign In button');
        $this->assertTrue(strpos($v, '<?php if ($forgotPasswordEnabled): ?>') < $forgot, 'still only shown when enabled');
    }

    public function testTheFormKeepsWorking(): void
    {
        $v = $this->src('views/login.php');
        foreach (['name="username"', 'name="password"', 'name="login_submit"', 'name="nu_csrf"', 'toggleForgotView', 'Sign In'] as $n) {
            $this->assertTrue(str_contains($v, $n), "login keeps $n");
        }
    }
}
