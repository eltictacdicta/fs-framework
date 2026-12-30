<?php

declare(strict_types=1);

namespace Tests\Core;

use FSFramework\Core\HtmlSanitizer;
use FSFramework\Form\FormHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

class InputHardeningTest extends TestCase
{
    public function testCustomCssCannotCloseTheStyleTag(): void
    {
        $html = (new HtmlSanitizer())->wrapInDocument('', 't', 'a{}</STYLE ><script>x</script>');

        $this->assertStringNotContainsString('</STYLE >', $html);
        $this->assertStringContainsString('a{}<\\/STYLE >', $html);
    }

    public function testFormHelperEscapesValuesAndLabels(): void
    {
        $form = FormHelper::create('f', ['csrf_protection' => false])
            ->add('nombre', FormHelper::TEXT, ['label' => '<i>L</i>', 'data' => '"><script>x</script>'])
            ->add('activo', FormHelper::CHECKBOX, ['data' => true])
            ->getForm();
        $html = FormHelper::render($form, ['class' => 'a"b']);

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<i>', $html);
        $this->assertStringContainsString('class="a&quot;b"', $html);
        $this->assertStringContainsString(' checked>', $html);
    }

    public function testSchemaRejectsNamesThatAreNotIdentifiers(): void
    {
        require_once FS_FOLDER . '/base/fs_schema.php';
        $parse = new \ReflectionMethod(\fs_schema::class, 'parseColumn');
        $xml = static fn (string $name): \SimpleXMLElement => new \SimpleXMLElement(
            '<columna><nombre>' . $name . '</nombre><tipo>integer</tipo></columna>'
        );

        $this->assertStringStartsWith('`codcliente` ', $parse->invoke(null, $xml('codcliente'), true));

        $this->expectException(\InvalidArgumentException::class);
        $parse->invoke(null, $xml('a` int); DROP TABLE x; --'), true);
    }

    public function testLegacyUploadChecksTheExtensionOfTheCustomName(): void
    {
        require_once FS_FOLDER . '/base/fs_chunked_upload.php';
        $class = new \ReflectionClass(\fs_chunked_upload::class); // @phpstan-ignore class.notFound (clase antigua fuera del autoload)
        $uploader = $class->newInstanceWithoutConstructor();
        foreach (['allowed_extensions' => ['xlsx'], 'max_file_size' => 100, 'request' => Request::create('/', 'POST')] as $name => $value) {
            $class->getProperty($name)->setValue($uploader, $value);
        }
        $receive = $class->getMethod('receive_chunk');

        $this->assertStringContainsString('no permitido: php', $receive->invoke($uploader, 'id', 'a.xlsx', 1, 1, 1, 'shell.php')['message']);
        $this->assertStringContainsString('no válido', $receive->invoke($uploader, 'id', 'a.xlsx', 1, 1, 1, '..')['message']);
    }
}
