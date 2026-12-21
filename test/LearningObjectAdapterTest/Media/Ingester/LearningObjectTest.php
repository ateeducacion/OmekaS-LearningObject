<?php
declare(strict_types=1);

namespace LearningObjectAdapterTest\Media\Ingester;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use LearningObjectAdapter\Media\Ingester\LearningObject;
use LearningObjectAdapter\Service\ScormPackageManager;
use Omeka\File\Downloader;
use Omeka\File\Uploader;
use Omeka\Entity\Media;
use Omeka\Api\Request;
use Omeka\Stdlib\ErrorStore;
use Omeka\File\TempFile;
use Laminas\View\Renderer\PhpRenderer;

class LearningObjectTest extends TestCase
{
    private LearningObject $ingester;
    private MockObject $downloader;
    private MockObject $uploader;
    private MockObject $scormPackageManager;
    private MockObject $media;
    private MockObject $request;
    private ErrorStore $errorStore;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->uploader = $this->createMock(Uploader::class);
        $this->scormPackageManager = $this->createMock(ScormPackageManager::class);
        
        $this->downloader = $this->createMock(Downloader::class);
        $this->ingester = new LearningObject(
            $this->uploader,
            $this->scormPackageManager,
            $this->downloader
        );
        
        $this->media = $this->createMock(Media::class);
        $this->request = $this->createMock(Request::class);
        $this->errorStore = new ErrorStore();
        
        // Get system temp directory and ensure it's writable
        $systemTempDir = sys_get_temp_dir();
        if (!is_writable($systemTempDir)) {
            $this->markTestSkipped('System temp directory is not writable');
            return;
        }
        
        // Create our test directory
        $this->tempDir = $systemTempDir . DIRECTORY_SEPARATOR . 'learning_object_ingester_test_' . uniqid();
        if (!mkdir($this->tempDir, 0777, true)) {
            $this->markTestSkipped('Could not create temp directory');
            return;
        }
        chmod($this->tempDir, 0777);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
    }

    public function testGetLabel(): void
    {
        $label = $this->ingester->getLabel();
        $this->assertEquals('Learning Object (Zip)', $label);
    }

    public function testGetDescription(): void
    {
        $description = $this->ingester->getDescription();
        $this->assertEquals('Ingest a SCORM ZIP package by upload or URL.', $description);
    }

    public function testGetFileExtensions(): void
    {
        $extensions = $this->ingester->getFileExtensions();
        $this->assertEquals(['zip'], $extensions);
    }

    public function testGetRenderer(): void
    {
        $renderer = $this->ingester->getRenderer();
        $this->assertEquals('LearningObject', $renderer);
    }

    public function testGetMediaTypes(): void
    {
        $mediaTypes = $this->ingester->getMediaTypes();
        $expected = ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'];
        $this->assertEquals($expected, $mediaTypes);
    }

    public function testIngestScormFromUrlWithoutUpload(): void
    {
        $path = $this->tempDir . '/download';
        $this->createValidScormZip($path);
        $url = 'https://example.org/files/course.zip?key=temporary';
        $this->request->method('getContent')->willReturn(['ingest_url' => $url]);
        $this->request->method('getFileData')->willReturn([]);
        $this->uploader->expects($this->never())->method('upload');
        $file = $this->createMock(TempFile::class);
        $file->method('getTempPath')->willReturn($path);
        $file->expects($this->once())->method('setSourceName')->with('course.zip')->willReturnSelf();
        $file->expects($this->once())->method('mediaIngestFile');
        $this->downloader->expects($this->once())->method('download')->with($url, $this->errorStore)
            ->willReturn($file);
        $this->scormPackageManager->expects($this->once())->method('isValidScormPackage')->willReturn(true);
        $this->scormPackageManager->expects($this->once())->method('extractScormPackage')->willReturn($this->tempDir);
        $this->scormPackageManager->method('getScormInfo')->willReturn(['entry_point' => 'index.html']);
        $this->media->expects($this->once())->method('setSource')->with('course.zip');

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);

        $this->assertSame([], $this->errorStore->getErrors());
    }

    public function testExplicitElpSourceIsRejectedBeforeDownloading(): void
    {
        $this->request->method('getContent')->willReturn([
            'ingest_url' => 'https://example.org/download.php?id=1',
            'o:source' => 'course.elp',
        ]);
        $this->downloader->expects($this->never())->method('download');

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);

        $this->assertMigrationAdvice();
    }

    public function testUrlPathIsDecodedForSourceName(): void
    {
        $path = $this->tempDir . '/download';
        $this->createValidScormZip($path);
        $this->request->method('getContent')->willReturn(['ingest_url' => 'https://example.org/my%20course.zip']);
        $this->downloader->method('download')->willReturn(new TempFile($path));
        $this->scormPackageManager->method('isValidScormPackage')->willReturn(true);
        $this->scormPackageManager->method('extractScormPackage')->willReturn($this->tempDir);
        $this->scormPackageManager->method('getScormInfo')->willReturn([]);
        $this->media->expects($this->once())->method('setSource')->with('my course.zip');

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);
    }

    public function testNonZipDownloadIsRejectedAndDeleted(): void
    {
        $path = $this->tempDir . '/download';
        file_put_contents($path, '<html>not a package</html>');
        $this->request->method('getContent')->willReturn(['ingest_url' => 'https://example.org/course.zip']);
        $this->downloader->method('download')->willReturn(new TempFile($path));

        $this->scormPackageManager->expects($this->never())->method('isValidScormPackage');

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);

        $this->assertArrayHasKey('scorm', $this->errorStore->getErrors());
        $this->assertFileDoesNotExist($path);
    }

    public function testRejectsLocalUrlBeforeDownload(): void
    {
        $this->request->method('getContent')->willReturn(['ingest_url' => 'file:///tmp/course.zip']);
        $this->downloader->expects($this->never())->method('download');

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);

        $this->assertArrayHasKey('ingest_url', $this->errorStore->getErrors());
    }

    public function testDownloadFailureStopsIngestion(): void
    {
        $this->request->method('getContent')->willReturn(['ingest_url' => 'https://example.org/course.zip']);
        $this->downloader->expects($this->once())->method('download')->willReturn(false);
        $this->scormPackageManager->expects($this->never())->method('extractScormPackage');
        $this->media->expects($this->never())->method('setData');

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);
    }

    public function testRejectsElpUrlBeforeDownloading(): void
    {
        $this->request->method('getContent')->willReturn(['ingest_url' => 'https://example.org/old.ELP?v=1']);
        $this->downloader->expects($this->never())->method('download');

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);

        $this->assertMigrationAdvice();
    }

    public function testRejectedScormDownloadIsDeleted(): void
    {
        $path = $this->tempDir . '/download';
        $this->createValidElpZip($path);
        $this->request->method('getContent')->willReturn(['ingest_url' => 'https://example.org/renamed.zip']);
        $this->downloader->method('download')->willReturn(new TempFile($path));
        $this->scormPackageManager->expects($this->once())->method('isValidScormPackage')->willReturn(false);
        $this->scormPackageManager->expects($this->never())->method('extractScormPackage');

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);

        $this->assertFileDoesNotExist($path);
        // A renamed eXeLearning project still gets the migration advice.
        $this->assertMigrationAdvice();
    }

    public function testScormFailureWithoutExeContentGetsNoMigrationAdvice(): void
    {
        $path = $this->tempDir . '/download';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('index.html', '<html></html>');
        $zip->close();
        $this->request->method('getContent')->willReturn(['ingest_url' => 'https://example.org/site.zip']);
        $this->downloader->method('download')->willReturn(new TempFile($path));
        $this->scormPackageManager->method('isValidScormPackage')->willReturn(false);

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);

        $this->assertArrayNotHasKey('elp', $this->errorStore->getErrors());
    }

    public function testIngestWithNoFiles(): void
    {
        $this->request->method('getContent')->willReturn([]);
        $this->request->method('getFileData')->willReturn([]);

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);

        $this->assertTrue($this->errorStore->hasErrors());
        $errors = $this->errorStore->getErrors();
        $this->assertArrayHasKey('error', $errors);
    }

    public function testIngestWithNoFileIndex(): void
    {
        $this->request->method('getContent')->willReturn([]);
        $this->request->method('getFileData')->willReturn(['file' => ['test.zip']]);

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);

        $this->assertTrue($this->errorStore->hasErrors());
        $errors = $this->errorStore->getErrors();
        $this->assertArrayHasKey('error', $errors);
    }

    public function testIngestWithInvalidFileIndex(): void
    {
        $this->request->method('getContent')->willReturn(['file_index' => 0]);
        $this->request->method('getFileData')->willReturn(['file' => []]);

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);

        $this->assertTrue($this->errorStore->hasErrors());
        $errors = $this->errorStore->getErrors();
        $this->assertArrayHasKey('error', $errors);
    }

    public function testIngestWithInvalidMediaType(): void
    {
        // Create a test file with invalid media type
        $testFile = $this->tempDir . '/test.txt';
        file_put_contents($testFile, 'not a zip file');
        clearstatcache(true, $testFile); // Clear cache before getting filesize
        $fileSize = filesize($testFile);

        $fileData = [
            'file' => [
                0 => [
                    'name' => 'test.zip',
                    'tmp_name' => $testFile,
                    'type' => 'text/plain',
                    'size' => $fileSize,
                    'error' => UPLOAD_ERR_OK
                ]
            ]
        ];

        $this->request->method('getContent')->willReturn(['file_index' => 0]);
        $this->request->method('getFileData')->willReturn($fileData);

        $this->uploader->expects($this->never())->method('upload');

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);

        $this->assertArrayHasKey('scorm', $this->errorStore->getErrors());
    }

    public function testIngestWithValidScormPackage(): void
    {
        // Create a valid zip file
        $zipPath = $this->tempDir . '/valid_scorm.zip';
        $this->createValidScormZip($zipPath);
        
        $fileData = [
            'file' => [
                0 => [
                    'name' => 'valid_scorm.zip',
                    'tmp_name' => $zipPath,
                    'type' => 'application/zip',
                    'size' => filesize($zipPath),
                    'error' => UPLOAD_ERR_OK
                ]
            ]
        ];

        // Create a TempFile mock that will be returned by the upload method
        $tempFile = $this->createMock(TempFile::class);
        $tempFile->method('getTempPath')->willReturn($zipPath);
        $tempFile->method('setSourceName')->willReturnSelf();
        $tempFile->method('mediaIngestFile')->willReturn(null);

        // Configure the mocks
        $this->request->method('getContent')->willReturn(['file_index' => 0]);
        $this->request->method('getFileData')->willReturn($fileData);

        // The upload method should return the TempFile mock
        $this->uploader->method('upload')
            ->willReturn($tempFile);

        $this->scormPackageManager->method('isValidScormPackage')
            ->with($tempFile)
            ->willReturn(true);
            
        $this->scormPackageManager->method('extractScormPackage')
            ->willReturn($this->tempDir . '/extracted');
            
        $this->scormPackageManager->method('getScormInfo')
            ->willReturn([
                'title' => 'Test SCORM',
                'entry_point' => 'index.html'
            ]);

        $this->media->expects($this->once())
            ->method('setData')
            ->with($this->callback(function ($data) {
                return isset($data['learning_object'])
                    && isset($data['learning_object_data']);
            }));

        $this->media->expects($this->once())
            ->method('setSource')
            ->with('valid_scorm.zip');

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);

        $this->assertFalse($this->errorStore->hasErrors());
    }
    public function testRejectsExeProjectsBeforeUpload(): void
    {
        $path = $this->tempDir . '/project';
        $this->createValidElpZip($path);
        $this->uploader->expects($this->never())->method('upload');
        $this->scormPackageManager->expects($this->never())->method('extractScormPackage');
        foreach (['course.elp', 'course.elpx'] as $name) {
            $this->errorStore = new ErrorStore();
            $request = new Request();
            $request->setContent(['file_index' => 0]);
            $request->setFileData(['file' => [['name' => $name, 'tmp_name' => $path]]]);
            $this->ingester->ingest($this->media, $request, $this->errorStore);
            $this->assertMigrationAdvice();
        }
    }

    private function assertMigrationAdvice(): void
    {
        $errors = $this->errorStore->getErrors();
        $this->assertArrayHasKey('elp', $errors);
        $message = (string) $errors['elp'][0];
        $this->assertStringContainsString('eXeLearning 4.x', $message);
        $this->assertStringContainsString('SCORM', $message);
    }

    public function testStoresTheDirectoryNameReturnedByTheManager(): void
    {
        $path = $this->tempDir . '/download';
        $this->createValidScormZip($path);
        $this->request->method('getContent')->willReturn(['ingest_url' => 'https://example.org/course.zip']);
        $this->downloader->method('download')->willReturn(new TempFile($path));
        $this->scormPackageManager->method('isValidScormPackage')->willReturn(true);
        $this->scormPackageManager->method('createExtractionDirectoryName')->willReturn('scorm_abc');
        $this->scormPackageManager->expects($this->once())->method('extractScormPackage')
            ->with($this->anything(), 'scorm_abc', $this->errorStore)
            ->willReturn($this->tempDir . '/original/scorm_abc_1');
        $this->scormPackageManager->method('getScormInfo')->willReturn(false);
        $this->scormPackageManager->expects($this->never())->method('deleteExtractedPackage');
        $this->media->expects($this->once())->method('setData')->with([
            'learning_object' => true,
            'learning_object_data' => [
                'type' => 'SCORM',
                'extraction_path' => 'scorm_abc_1',
                'scorm_info' => [],
            ],
        ]);

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);

        $this->assertFalse($this->errorStore->hasErrors());
    }

    public function testExtractedPackageIsDeletedWhenStoringFails(): void
    {
        $path = $this->tempDir . '/download';
        $this->createValidScormZip($path);
        $errorStore = $this->errorStore;
        $file = $this->createMock(TempFile::class);
        $file->method('getTempPath')->willReturn($path);
        $file->method('mediaIngestFile')->willReturnCallback(function () use ($errorStore) {
            $errorStore->addError('o:media', 'Could not store the file.');
        });
        $this->request->method('getContent')->willReturn(['ingest_url' => 'https://example.org/course.zip']);
        $this->downloader->method('download')->willReturn($file);
        $this->scormPackageManager->method('isValidScormPackage')->willReturn(true);
        $this->scormPackageManager->method('extractScormPackage')->willReturn($this->tempDir . '/original/scorm_x');
        $this->scormPackageManager->expects($this->once())->method('deleteExtractedPackage')->with('scorm_x');

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);
    }

    public function testUploadWithoutFileNameIsRejected(): void
    {
        $this->request->method('getContent')->willReturn(['file_index' => 0]);
        $this->request->method('getFileData')->willReturn(['file' => [0 => ['tmp_name' => '/tmp/x']]]);
        $this->uploader->expects($this->never())->method('upload');

        $this->ingester->ingest($this->media, $this->request, $this->errorStore);

        $this->assertArrayHasKey('error', $this->errorStore->getErrors());
    }

    public function testForm(): void
    {
        $view = $this->createMock(PhpRenderer::class);
        $view->method('formRow')->willReturn('<input type="file">');

        $formHtml = $this->ingester->form($view);

        $this->assertIsString($formHtml);
        $this->assertStringContainsString('<input type="file">', $formHtml);
    }

    private function createValidScormZip(string $path): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE) !== true) {
            $this->markTestSkipped('Could not create zip archive');
            return;
        }
        $zip->addFromString('imsmanifest.xml', $this->getValidManifestContent());
        $zip->addFromString('index.html', '<html><body>SCORM Content</body></html>');
        $zip->close();
        
        // Verify the file was created
        if (!file_exists($path)) {
            $this->markTestSkipped('Failed to create zip file at: ' . $path);
        }
    }

    private function createValidElpZip(string $path): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE) !== true) {
            $this->markTestSkipped('Could not create zip archive');
            return;
        }
        $zip->addFromString('content.xml', '<content></content>');
        $zip->addFromString('index.html', '<html><body>eXeLearning Content</body></html>');
        $zip->close();
        
        // Verify the file was created
        if (!file_exists($path)) {
            $this->markTestSkipped('Failed to create elp file at: ' . $path);
        }
    }

    private function getValidManifestContent(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>
<manifest identifier="test_scorm" version="1.0" 
          xmlns="http://www.imsglobal.org/xsd/imscp_v1p1"
          xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_v1p3">
    <metadata>
        <schema>ADL SCORM</schema>
        <schemaversion>2004 4th Edition</schemaversion>
    </metadata>
    <organizations default="test_org">
        <organization identifier="test_org">
            <title>Test SCORM Package</title>
            <item identifier="item_1" identifierref="resource_1">
                <title>Test Item</title>
            </item>
        </organization>
    </organizations>
    <resources>
        <resource identifier="resource_1" type="webcontent" adlcp:scormType="sco" href="index.html">
            <file href="index.html"/>
        </resource>
    </resources>
</manifest>';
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
