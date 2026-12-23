<?php

namespace App\Tests\Entity;

use App\Entity\User;
use App\Entity\UserSettings;
use PHPUnit\Framework\TestCase;

/**
 * Las preferencias de la cabecera con ola se guardan limpias: solo lo que el
 * usuario ha cambiado, dentro de rango y con claves conocidas.
 */
class UserSettingsTest extends TestCase
{
    private function settings(): UserSettings
    {
        return new UserSettings(new User());
    }

    public function testSinCambiosGuardaArrayVacioYResuelveLosValoresPorDefecto(): void
    {
        $settings = $this->settings();

        self::assertSame([], $settings->getBannerPreferences());
        self::assertSame(UserSettings::BANNER_DEFAULTS, $settings->getResolvedBannerPreferences());
    }

    public function testLosValoresPorDefectoNoSeGuardan(): void
    {
        $settings = $this->settings()->setBannerPreferences(UserSettings::BANNER_DEFAULTS);

        self::assertSame([], $settings->getBannerPreferences());
    }

    public function testLosValoresPorDefectoEstanEnElCentroDeSuRango(): void
    {
        foreach (UserSettings::BANNER_RANGES as $key => [$min, $max]) {
            self::assertEqualsWithDelta(($min + $max) / 2, UserSettings::BANNER_DEFAULTS[$key], 0.0001, $key);
        }
        foreach (UserSettings::BANNER_CHOICES as $key => $choices) {
            self::assertContains(UserSettings::BANNER_DEFAULTS[$key], $choices, $key);
        }
    }

    public function testGuardaSoloLoQueCambia(): void
    {
        $settings = $this->settings()->setBannerPreferences([
            'speed' => 1.3,
            'lines' => 80,
            'palette' => 'esmeralda',
            'effect' => 'wave',
        ]);

        self::assertSame(['lines' => 80, 'palette' => 'esmeralda'], $settings->getBannerPreferences());
        self::assertSame(80, $settings->getResolvedBannerPreferences()['lines']);
        self::assertSame(1.3, $settings->getResolvedBannerPreferences()['speed']);
    }

    public function testAjustaLosNumerosASuRango(): void
    {
        $settings = $this->settings()->setBannerPreferences([
            'speed' => 40,
            'alpha' => 0.1,
            'lines' => 5,
            'amplitude' => 99,
            'spread' => -3,
        ]);

        self::assertSame([
            'speed' => 2.6,
            'alpha' => 0.5,
            'lines' => 30,
            'amplitude' => 1.5,
            'spread' => 0.0,
        ], $settings->getBannerPreferences());
    }

    public function testRedondeaLineasAEnteroYElRestoADosDecimales(): void
    {
        $settings = $this->settings()->setBannerPreferences([
            'lines' => 72.6,
            'speed' => 0.4567,
            'alpha' => 1.0000000001, // es el valor por defecto
        ]);

        self::assertSame(['lines' => 73, 'speed' => 0.46], $settings->getBannerPreferences());
    }

    public function testAdmiteNumerosComoTextoComoLleganDeUnFormulario(): void
    {
        $settings = $this->settings()->setBannerPreferences(['speed' => '2', 'lines' => '45']);

        self::assertSame(['speed' => 2.0, 'lines' => 45], $settings->getBannerPreferences());
    }

    public function testDescartaClavesDesconocidasYValoresInvalidos(): void
    {
        $settings = $this->settings()->setBannerPreferences([
            'width' => 2,
            'seed' => 'otra',
            'speed' => 'rapido',
            'lines' => true,
            'alpha' => INF,
            'effect' => 'fuego',
            'palette' => 3,
            'amplitude' => null,
        ]);

        self::assertSame([], $settings->getBannerPreferences());
    }

    public function testAlResolverIgnoraLoQueSeHayaMetidoAManoEnBd(): void
    {
        $settings = $this->settings();
        // Doctrine hidrata sin pasar por el setter
        (new \ReflectionProperty(UserSettings::class, 'bannerPreferences'))
            ->setValue($settings, ['speed' => 9, 'palette' => 'inventada', 'width' => 2]);

        $resolved = $settings->getResolvedBannerPreferences();

        self::assertSame(2.6, $resolved['speed']);
        self::assertSame('oceano', $resolved['palette']);
        self::assertArrayNotHasKey('width', $resolved);
    }
}
