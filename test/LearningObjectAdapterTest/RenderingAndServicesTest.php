<?php

declare(strict_types=1);

namespace LearningObjectAdapterTest;

use LearningObjectAdapter\Media\Renderer\LearningObject;
use LearningObjectAdapter\View\Helper\FormatFileSize;
use LearningObjectAdapter\View\Helper\MediaThumbnail;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\MediaRepresentation;
use LearningObjectAdapter\Service\ScormPackageManager;
use Omeka\File\Store\StoreInterface;
use PHPUnit\Framework\TestCase;

class RenderingAndServicesTest extends TestCase
{
    private function view()
    {
        return new class extends PhpRenderer {
            public $partialArguments;

            public function partial($name, array $arguments)
            {
                $this->partialArguments = $arguments;
                TestCase::assertSame('common/scorm-package', $name);
                return '<iframe></iframe>';
            }

            public function basePath()
            {
                return '/omeka';
            }

            public function escapeHtml($value)
            {
                return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
            }

            public function escapeHtmlAttr($value)
            {
                return $this->escapeHtml($value);
            }

            public function translate($value)
            {
                return $value;
            }

            public function assetUrl($file, $module)
            {
                return "/omeka/modules/$module/asset/$file";
            }

            public function headLink()
            {
                return $this;
            }

            public function appendStylesheet($href)
            {
                $this->stylesheets[] = $href;
                return $this;
            }

            public $stylesheets = [];
        };
    }

    private function packageManager(): ScormPackageManager
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getLocalPath')->willReturn('/tmp/scorm');
        $store->method('getUri')->willReturnCallback(fn ($path) => 'https://example.org/files/' . $path);
        return new ScormPackageManager($store);
    }

    public function testRendererShowsMessageWithoutPackageData(): void
    {
        $renderer = new LearningObject($this->packageManager());
        $view = $this->view();
        $media = new MediaRepresentation();
        $invalidData = [[], ['learning_object_data' => 'invalid'], ['learning_object_data' => ['type' => 'Other']]];
        foreach ($invalidData as $data) {
            $media->data = $data;
            $html = $renderer->render($view, $media);
            $this->assertStringContainsString('No learning object data available.', $html);
            $this->assertNull($view->partialArguments);
        }
        $this->assertSame(
            '/omeka/modules/LearningObjectAdapter/asset/css/learning-object.css',
            $view->stylesheets[0]
        );
    }

    public function testRendererPassesLaunchUrlToPartial(): void
    {
        $renderer = new LearningObject($this->packageManager());
        $view = $this->view();
        $media = new MediaRepresentation();
        foreach (['SCORM', 'eXeLearning'] as $type) {
            $media->data = ['learning_object_data' => [
                'type' => $type,
                'extraction_path' => 'scorm_abc',
                'scorm_info' => ['title' => 'Course', 'entry_point' => 'html/start page.html?lang=es'],
            ]];
            $this->assertStringContainsString('<iframe></iframe>', $renderer->render($view, $media));
            $this->assertSame($media, $view->partialArguments['media']);
            $this->assertSame('Course', $view->partialArguments['scormInfo']['title']);
            $this->assertSame(
                'https://example.org/files/zips/original/scorm_abc/html/start%20page.html?lang=es',
                $view->partialArguments['launchUrl']
            );
        }
    }

    public function testRendererOmitsLaunchUrlForUnsafeDirectory(): void
    {
        $renderer = new LearningObject($this->packageManager());
        $view = $this->view();
        $media = new MediaRepresentation();
        $media->data = ['learning_object_data' => ['type' => 'SCORM', 'extraction_path' => '../secret']];
        $renderer->render($view, $media);
        $this->assertNull($view->partialArguments['launchUrl']);
        $this->assertSame([], $view->partialArguments['scormInfo']);
    }

    public function testThumbnailHelperFallsBackAndEscapesAttributes(): void
    {
        $helper = new MediaThumbnail();
        $helper->setView($this->view());
        $media = new MediaRepresentation();
        $this->assertSame('default thumbnail', $helper(new \stdClass()));
        $media->ingester = 'upload';
        $this->assertSame('default thumbnail', $helper($media));
        $media->ingester = 'LearningObject';
        $media->thumbnails = true;
        $this->assertSame('default thumbnail', $helper($media));
        $media->thumbnails = false;
        $this->assertStringContainsString('learning-object-thumbnail', $helper($media));
        $html = $helper($media, 'medium', ['class' => 'custom']);
        $this->assertStringContainsString('custom learning-object-thumbnail', $html);
        $this->assertStringContainsString('&lt;Course&gt;', $html);
    }

    public function testFileSizeFormatting(): void
    {
        $helper = new FormatFileSize();
        foreach ([-5 => '0 bytes', 0 => '0 bytes', 1 => '1 byte', 2 => '2 bytes', 1024 => '1.00 KB',
            1048576 => '1.00 MB', 1073741824 => '1.00 GB'] as $bytes => $expected) {
            $this->assertSame($expected, $helper($bytes));
        }
    }

    public function testFactoriesWireTheirServices(): void
    {
        $store = $this->createMock(\Omeka\File\Store\StoreInterface::class);
        $store->method('getLocalPath')->with('zips')->willReturn('/tmp/scorm');
        $manager = new \LearningObjectAdapter\Service\ScormPackageManager($store);
        $container = $this->createMock(\Interop\Container\ContainerInterface::class);
        $container->method('get')->willReturnMap([
            ['Omeka\File\Store', $store],
            ['Omeka\File\Uploader', new \Omeka\File\Uploader()],
            ['Omeka\File\Downloader', $this->createMock(\Omeka\File\Downloader::class)],
            ['Omeka\ApiManager', new \Omeka\Api\Manager()],
            ['Omeka\Job\Dispatcher', new \Omeka\Job\Dispatcher()],
            [\LearningObjectAdapter\Service\ScormPackageManager::class, $manager],
        ]);
        $factory = new \LearningObjectAdapter\Service\ScormPackageManagerFactory();
        $this->assertInstanceOf(get_class($manager), $factory($container, get_class($manager)));
        $factory = new \LearningObjectAdapter\Media\Ingester\LearningObjectFactory();
        $this->assertInstanceOf(\LearningObjectAdapter\Media\Ingester\LearningObject::class, $factory($container, ''));
        $factory = new \LearningObjectAdapter\Media\Renderer\LearningObjectFactory();
        $this->assertInstanceOf(LearningObject::class, $factory($container, ''));
        $factory = new \LearningObjectAdapter\Service\ViewHelper\MediaThumbnailFactory();
        $this->assertInstanceOf(MediaThumbnail::class, $factory($container, MediaThumbnail::class));
    }
}
