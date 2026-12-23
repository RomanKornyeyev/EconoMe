<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use App\Entity\Traits\TimestampableEntity;

#[ORM\Entity]
#[ORM\Table(name: "user_settings")]
#[ORM\HasLifecycleCallbacks]
class UserSettings
{
    use TimestampableEntity;

    /**
     * Valores por defecto de la cabecera con ola. Los numéricos quedan en el
     * centro de su rango, para que en los sliders se vean en el medio.
     * Tienen que coincidir con WAVE_DEFAULTS (assets/js/wave_backdrop.js).
     */
    public const BANNER_DEFAULTS = [
        'effect' => 'wave',
        'speed' => 1.3,
        'alpha' => 1.0,     // intensidad
        'lines' => 60,
        'amplitude' => 1.0,
        'spread' => 1.0,    // apertura
        'palette' => 'oceano',
    ];

    /** Rangos [mín, máx] de los valores numéricos. lines es entero. */
    public const BANNER_RANGES = [
        'speed' => [0.0, 2.6],
        'alpha' => [0.5, 1.5],
        'lines' => [30, 90],
        'amplitude' => [0.5, 1.5],
        'spread' => [0.0, 2.0],
    ];

    /** Valores admitidos de las opciones de texto. */
    public const BANNER_CHOICES = [
        'effect' => ['wave', 'none'],
        'palette' => ['oceano', 'primario', 'esmeralda', 'atardecer'],
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: "integer")]
    private ?int $id = null;

    #[ORM\OneToOne(targetEntity: User::class, inversedBy: "settings")]
    #[ORM\JoinColumn(nullable: false, onDelete: "CASCADE")]
    private User $user;

    #[ORM\Column(type: "boolean", options: ["default" => true])]
    private bool $isSearchable = true;

    #[ORM\Column(type: "boolean", options: ["default" => true])]
    private bool $allowFriendRequests = true;

    /**
     * Nombres de los tours de onboarding ya vistos (o saltados) por el usuario.
     * Ej: ["dashboard", "transactions", "categories"]
     *
     * @var string[]
     */
    #[ORM\Column(type: "json")]
    private array $completedTours = [];

    /**
     * Personalización de la cabecera con ola (components/_wave_header.html.twig).
     * Solo guarda lo que el usuario ha cambiado respecto a los valores por
     * defecto: sin cambios, []. Así, si un valor por defecto cambia, quien no
     * lo tocó recibe el nuevo.
     *
     * Claves, rangos y valores por defecto: BANNER_DEFAULTS, BANNER_RANGES y
     * BANNER_CHOICES. El setter limpia lo que recibe (ver
     * normalizeBannerPreferences), así que aquí nunca hay valores inválidos.
     *
     * @var array<string, int|float|string>
     */
    #[ORM\Column(type: "json")]
    private array $bannerPreferences = [];

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function isSearchable(): bool
    {
        return $this->isSearchable;
    }

    public function setIsSearchable(bool $isSearchable): self
    {
        $this->isSearchable = $isSearchable;
        return $this;
    }

    public function allowFriendRequests(): bool
    {
        return $this->allowFriendRequests;
    }

    public function setAllowFriendRequests(bool $allowFriendRequests): self
    {
        $this->allowFriendRequests = $allowFriendRequests;
        return $this;
    }

    /**
     * @return string[]
     */
    public function getCompletedTours(): array
    {
        return $this->completedTours;
    }

    public function hasCompletedTour(string $name): bool
    {
        return in_array($name, $this->completedTours, true);
    }

    public function markTourCompleted(string $name): self
    {
        if (!$this->hasCompletedTour($name)) {
            $this->completedTours[] = $name;
        }
        return $this;
    }

    /**
     * @return array<string, int|float|string>
     */
    public function getBannerPreferences(): array
    {
        return $this->bannerPreferences;
    }

    /**
     * Valores por defecto con lo que haya cambiado el usuario encima: lo que
     * necesita la cabecera para pintarse.
     *
     * @return array<string, int|float|string>
     */
    public function getResolvedBannerPreferences(): array
    {
        // Se vuelve a limpiar por si la fila se tocó a mano en BD
        return array_merge(self::BANNER_DEFAULTS, self::normalizeBannerPreferences($this->bannerPreferences));
    }

    /**
     * Guarda las preferencias ya limpias (ver normalizeBannerPreferences).
     * Admite números como texto ("1.3"), tal cual llegan de un formulario.
     *
     * @param array<string, mixed> $bannerPreferences
     */
    public function setBannerPreferences(array $bannerPreferences): self
    {
        $this->bannerPreferences = self::normalizeBannerPreferences($bannerPreferences);
        return $this;
    }

    /**
     * - Claves desconocidas: fuera.
     * - Numéricos: ajustados a su rango; lines a entero, el resto a 2 decimales
     *   (sin redondear, un 1.3000000001 no se reconocería como el valor por
     *   defecto). Lo que no es numérico: fuera.
     * - Opciones de texto fuera de su lista: fuera.
     * - Lo que coincide con el valor por defecto: fuera.
     *
     * @param array<mixed> $preferences
     * @return array<string, int|float|string>
     */
    private static function normalizeBannerPreferences(array $preferences): array
    {
        $clean = [];

        foreach ($preferences as $key => $value) {
            if (isset(self::BANNER_RANGES[$key])) {
                $isNumber = is_int($value) || is_float($value) || (is_string($value) && is_numeric($value));
                if (!$isNumber || !is_finite((float) $value)) {
                    continue;
                }
                [$min, $max] = self::BANNER_RANGES[$key];
                $value = max($min, min($max, (float) $value));
                $value = is_int(self::BANNER_DEFAULTS[$key]) ? (int) round($value) : round($value, 2) + 0.0; // + 0.0: que -0 no quede como -0.0
            } elseif (isset(self::BANNER_CHOICES[$key])) {
                if (!is_string($value) || !in_array($value, self::BANNER_CHOICES[$key], true)) {
                    continue;
                }
            } else {
                continue;
            }

            if ($value !== self::BANNER_DEFAULTS[$key]) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
