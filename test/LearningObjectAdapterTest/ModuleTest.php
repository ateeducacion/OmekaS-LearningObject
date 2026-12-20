<?php
declare(strict_types=1);

namespace LearningObjectAdapterTest;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use LearningObjectAdapter\Module;
use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Omeka\Entity\Media;
use Omeka\File\Store\StoreInterface;
use LearningObjectAdapter\Service\ScormPackageManager;

class ModuleTest extends TestCase
{
    private Module $module;
    private MockObject $sharedEventManager;
    private MockObject $serviceLocator;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->module = new Module();
        $this->sharedEventManager = $this->createMock(SharedEventManagerInterface::class);
        $this->serviceLocator = $this->createMock(ServiceLocatorInterface::class);
        
        // Create a temporary directory for testing
        $this->tempDir = sys_get_temp_dir() . '/learning_object_test_' . uniqid();
        mkdir($this->tempDir, 0755, true);
        
        // Set the service locator on the module
        $this->module->setServiceLocator($this->serviceLocator);
    }

    protected function tearDown(): void
    {
        // Clean up temporary directory
        if (is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
    }

    public function testGetConfig(): void
    {
        $config = $this->module->getConfig();
        
        $this->assertIsArray($config);
        $this->assertArrayHasKey('media_ingesters', $config);
        $this->assertArrayHasKey('media_renderers', $config);
        $this->assertArrayHasKey('service_manager', $config);
    }

    public function testAttachListeners(): void
    {
        $this->sharedEventManager
            ->expects($this->once())
            ->method('attach')
            ->with(
                'Omeka\Entity\Media',
                'entity.remove.post',
                [$this->module, 'handleMediaDeletion']
            );

        $this->module->attachListeners($this->sharedEventManager);
    }

    public function testHandleMediaDeletionWithLearningObjectMedia(): void
    {
        // Create test directory structure
        $extractionPath = 'scorm_test_123';
        $fullPath = $this->tempDir . '/original/' . $extractionPath;
        mkdir($fullPath, 0755, true);
        file_put_contents($fullPath . '/test_file.txt', 'test content');

        // Mock media with learning object data
        $media = $this->createMock(Media::class);
        $media->method('getData')->willReturn([
            'learning_object' => true,
            'learning_object_data' => [
                'extraction_path' => $extractionPath
            ]
        ]);


        // Mock store
        $store = $this->createMock(StoreInterface::class);
        $store->method('getLocalPath')->with('zips')->willReturn($this->tempDir);

        $scormPackageManager = new ScormPackageManager($store);

        // Configure service locator
        $this->serviceLocator->method('get')->willReturnMap([
            [ScormPackageManager::class, $scormPackageManager],
            ['Omeka\File\Store', $store]
        ]);

        $event = new Event('entity.remove.post', $media);

        // Verify directory exists before deletion
        $this->assertTrue(is_dir($fullPath));
        $this->assertTrue(file_exists($fullPath . '/test_file.txt'));

        // Handle media deletion
        $this->module->handleMediaDeletion($event);

        // Verify directory was deleted
        $this->assertFalse(is_dir($fullPath));
    }

    public function testHandleMediaDeletionWithNonLearningObjectMedia(): void
    {
        // Create test directory structure
        $extractionPath = 'scorm_test_456';
        $fullPath = $this->tempDir . '/original/' . $extractionPath;
        mkdir($fullPath, 0755, true);
        file_put_contents($fullPath . '/test_file.txt', 'test content');

        // Mock media without learning object data
        $media = $this->createMock(Media::class);
        $media->method('getData')->willReturn([
            'some_other_data' => true
        ]);


        $event = new Event('entity.remove.post', $media);

        // Handle media deletion
        $this->module->handleMediaDeletion($event);

        // Verify directory still exists (should not be deleted)
        $this->assertTrue(is_dir($fullPath));
        $this->assertTrue(file_exists($fullPath . '/test_file.txt'));
    }

    public function testHandleMediaDeletionWithMissingExtractionPath(): void
    {
        // Mock media with learning object data but missing extraction path
        $media = $this->createMock(Media::class);
        $media->method('getData')->willReturn([
            'learning_object' => true,
            'learning_object_data' => [
                'type' => 'SCORM'
                // Missing extraction_path
            ]
        ]);


        $event = new Event('entity.remove.post', $media);

        // This should not throw an exception
        $this->module->handleMediaDeletion($event);
        
        // Test passes if no exception is thrown
        $this->assertTrue(true);
    }

    public function testHandleMediaDeletionWithNonExistentDirectory(): void
    {
        // Mock media with learning object data pointing to non-existent directory
        $media = $this->createMock(Media::class);
        $media->method('getData')->willReturn([
            'learning_object' => true,
            'learning_object_data' => [
                'extraction_path' => 'non_existent_directory'
            ]
        ]);


        // Mock store
        $store = $this->createMock(StoreInterface::class);
        $store->method('getLocalPath')->with('zips')->willReturn($this->tempDir);

        $scormPackageManager = new ScormPackageManager($store);

        // Configure service locator
        $this->serviceLocator->method('get')->willReturnMap([
            [ScormPackageManager::class, $scormPackageManager],
            ['Omeka\File\Store', $store]
        ]);

        $event = new Event('entity.remove.post', $media);

        // This should not throw an exception
        $this->module->handleMediaDeletion($event);
        
        // Test passes if no exception is thrown
        $this->assertTrue(true);
    }

    public function testHandleMediaDeletionRefusesUnsafeExtractionPath(): void
    {
        $outside = $this->tempDir . '/outside';
        mkdir($this->tempDir . '/zips/original', 0755, true);
        mkdir($outside, 0755, true);
        $media = new Media();
        $media->setData([
            'learning_object' => true,
            'learning_object_data' => ['extraction_path' => '../../outside'],
        ]);
        $store = $this->createMock(StoreInterface::class);
        $store->method('getLocalPath')->with('zips')->willReturn($this->tempDir . '/zips');
        $this->serviceLocator->method('get')->willReturnMap([
            [ScormPackageManager::class, new ScormPackageManager($store)],
        ]);

        $this->module->handleMediaDeletion(new Event('entity.remove.post', $media));

        $this->assertDirectoryExists($outside);
    }

    public function testHandleMediaDeletionIgnoresUnexpectedTargets(): void
    {
        $this->serviceLocator->expects($this->never())->method('get');

        $this->module->handleMediaDeletion(new Event('entity.remove.post', new \stdClass()));
        $this->module->handleMediaDeletion(new Event('entity.remove.post'));
        $this->addToAssertionCount(1);
    }

    public function testLifecycleAndConfigurationForm(): void
    {
        $settings = new class {
            public $values = [];

            public function get($name, $default)
            {
                return $this->values[$name] ?? $default;
            }

            public function set($name, $value)
            {
                $this->values[$name] = $value;
            }
        };
        $this->serviceLocator->method('get')->willReturnMap([
            ['Config', []], ['Omeka\Settings', $settings],
        ]);
        $this->module->install($this->serviceLocator);
        $this->module->uninstall($this->serviceLocator);
        $view = new class extends \Laminas\View\Renderer\PhpRenderer {
            public $form;

            public function formCollection($form, $wrap = true)
            {
                $this->form = $form;
                return 'form';
            }
        };
        $this->assertSame('form', $this->module->getConfigForm($view));
        $this->assertSame('1', $view->form->get('activate_LearningObjectAdapter_cb')->getValue());
        $controller = $this->createMock(\Laminas\Mvc\Controller\AbstractController::class);
        $controller->method('params')->willReturn(new class {
            public function fromPost()
            {
                return [];
            }
        });
        $this->module->handleConfigForm($controller);
        $this->assertSame(0, $settings->values['activate_LearningObjectAdapter']);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
