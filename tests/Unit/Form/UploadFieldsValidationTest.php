<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Form;

use ChamberOrchestra\CmsBundle\Form\Type\DynamicEntryType;
use ChamberOrchestra\CmsBundle\Form\Type\FileType;
use ChamberOrchestra\CmsBundle\Form\Type\ImageType;
use ChamberOrchestra\FileBundle\Storage\StorageResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validation;

/**
 * The file and image fields hold the limits of the editor upload: also in the nested forms of the content types.
 */
final class UploadFieldsValidationTest extends TestCase
{
    /** @var list<string> */
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @\unlink($f);
        }
    }

    private function upload(string $bytes, string $name): UploadedFile
    {
        $path = \tempnam(\sys_get_temp_dir(), 'up-') ?: throw new \RuntimeException('tmp');
        \file_put_contents($path, $bytes);
        $this->tmp[] = $path;

        return new UploadedFile($path, $name, null, \UPLOAD_ERR_OK, true);
    }

    private static function png(int $w = 2, int $h = 2): string
    {
        $im = new \Imagick();
        $im->newImage($w, $h, 'white', 'png');

        return $im->getImageBlob();
    }

    private function factory(): \Symfony\Component\Form\FormFactoryInterface
    {
        $storage = $this->createStub(StorageResolver::class);

        return Forms::createFormFactoryBuilder()
            ->addExtension(new HttpFoundationExtension())
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->addType(new DynamicEntryType($storage))
            ->addType(new FileType())
            ->addType(new ImageType())
            ->getFormFactory();
    }

    /**
     * @param array<string, mixed> $submit
     */
    private function submit(string $type, array $submit): FormInterface
    {
        $form = $this->factory()->createBuilder()->add('f', $type)->getForm();
        $form->submit(['f' => $submit]);

        return $form;
    }

    public function testImageFieldRejectsAScriptInAPicture(): void
    {
        self::assertFalse($this->submit(ImageType::class, ['file' => $this->upload('<?php system($_GET[1]);', 'a.jpg')])->isValid());
        self::assertFalse($this->submit(ImageType::class, ['file' => $this->upload('<svg onload="alert(1)"/>', 'a.svg')])->isValid());
    }

    public function testImageFieldRejectsTooManyPixels(): void
    {
        $side = 5100;

        self::assertFalse($this->submit(ImageType::class, ['file' => $this->upload(self::png($side, $side), 'big.png')])->isValid());
    }

    public function testImageFieldAcceptsAPicture(): void
    {
        $form = $this->submit(ImageType::class, ['file' => $this->upload(self::png(), 'a.png')]);

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
    }

    public function testFileFieldRejectsAnExecutableAndAScript(): void
    {
        self::assertFalse($this->submit(FileType::class, ['file' => $this->upload('<?php echo 1;', 'a.php')])->isValid());
        self::assertFalse($this->submit(FileType::class, ['file' => $this->upload('<html><script>alert(1)</script>', 'a.html')])->isValid());
    }

    public function testFileFieldKeepsItsOwnTypes(): void
    {
        $form = $this->factory()->createBuilder()->add('f', FileType::class, ['mime_types' => ['application/pdf']])->getForm();
        $form->submit(['f' => ['file' => $this->upload("a;b\n", 'a.csv')]]);

        self::assertFalse($form->isValid(), 'a field that asks for PDF only does not take CSV');
    }

    public function testNestedCollectionImageIsValidatedToo(): void
    {
        $schema = [['name' => 'items', 'type' => 'collection', 'schema' => [['name' => 'pic', 'type' => 'image']]]];
        $form = $this->factory()->createBuilder()->add('data', DynamicEntryType::class, ['schema' => $schema])->getForm();
        $form->setData(['data' => ['items' => []]]);
        $form->submit(['data' => ['items' => [['pic' => ['file' => $this->upload('<svg onload="alert(1)"/>', 'a.svg')]]]]]);

        self::assertFalse($form->isValid());
    }
}
