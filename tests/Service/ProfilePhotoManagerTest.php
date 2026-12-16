<?php

namespace App\Tests\Service;

use App\Form\ProfileType;
use App\Entity\User;
use App\Service\ProfilePhotoManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validation;

/**
 * Fotos de perfil: solo JPG, PNG, WebP y GIF, tanto en el formulario como al
 * guardar, y la extensión siempre según el contenido, no la del nombre.
 * Ficheros reales en un directorio temporal.
 */
class ProfilePhotoManagerTest extends TestCase
{
    private const PNG_1PX = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(document.cookie)</script></svg>';

    private string $dir;
    private Filesystem $fs;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->dir = sys_get_temp_dir() . '/econome-photo-test-' . bin2hex(random_bytes(4));
        $this->fs->mkdir($this->dir . '/upload');
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->dir);
    }

    /** Un fichero subido (modo test: sin is_uploaded_file) con el contenido y el nombre dados. */
    private function upload(string $contents, string $clientName): UploadedFile
    {
        $path = $this->dir . '/upload/' . bin2hex(random_bytes(4));
        file_put_contents($path, $contents);

        return new UploadedFile($path, $clientName, null, null, true);
    }

    private function manager(): ProfilePhotoManager
    {
        return new ProfilePhotoManager($this->dir . '/photos');
    }

    public function testGuardaUnPngConSuExtension(): void
    {
        $path = $this->manager()->storeForUser(7, $this->upload(base64_decode(self::PNG_1PX), 'foto.png'));

        $this->assertMatchesRegularExpression('#^media/users/profile_photo/7/[0-9a-f]{32}\.png$#', $path);
        $this->assertFileExists($this->dir . '/photos/7/' . basename($path));
    }

    /** La extensión del nombre la elige quien sube el fichero: no cuenta. */
    public function testLaExtensionSaleDelContenidoNoDelNombre(): void
    {
        $path = $this->manager()->storeForUser(7, $this->upload(base64_decode(self::PNG_1PX), 'foto.html'));

        $this->assertStringEndsWith('.png', $path);
    }

    /** @return iterable<string, array{string, string}> */
    public static function noAdmitidos(): iterable
    {
        yield 'SVG con script' => [self::SVG, 'foto.svg'];
        yield 'SVG disfrazado de PNG' => [self::SVG, 'foto.png'];
        yield 'HTML' => ['<!DOCTYPE html><html><body><script>alert(1)</script></body></html>', 'foto.jpg'];
    }

    #[DataProvider('noAdmitidos')]
    public function testElServicioRechazaLoQueNoEsUnaFotoAdmitida(string $contents, string $clientName): void
    {
        $this->expectException(\InvalidArgumentException::class);

        try {
            $this->manager()->storeForUser(7, $this->upload($contents, $clientName));
        } finally {
            $this->assertSame([], glob($this->dir . '/photos/7/*') ?: [], 'no debe quedar nada guardado');
        }
    }

    #[DataProvider('noAdmitidos')]
    public function testElFormularioRechazaLoQueNoEsUnaFotoAdmitida(string $contents, string $clientName): void
    {
        $form = $this->submitPhoto($this->upload($contents, $clientName));

        $this->assertFalse($form->get('profilePhotoFile')->isValid());
        $this->assertSame('La foto tiene que ser JPG, PNG, WebP o GIF.', $form->get('profilePhotoFile')->getErrors()->current()->getMessage());
    }

    public function testElFormularioAdmiteUnPng(): void
    {
        $form = $this->submitPhoto($this->upload(base64_decode(self::PNG_1PX), 'foto.png'));

        $this->assertCount(0, $form->get('profilePhotoFile')->getErrors());
    }

    /** ProfileType real con validación, sin CSRF. */
    private function submitPhoto(UploadedFile $file): \Symfony\Component\Form\FormInterface
    {
        $form = Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->addExtension(new HttpFoundationExtension())
            ->getFormFactory()
            ->create(ProfileType::class, new User(), ['csrf_protection' => false]);

        $form->submit(['profilePhotoFile' => $file], false);

        return $form;
    }
}
