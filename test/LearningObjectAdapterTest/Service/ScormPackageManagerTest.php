<?php
declare(strict_types=1);

namespace LearningObjectAdapterTest\Service;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use LearningObjectAdapter\Service\ScormPackageManager;
use Omeka\File\TempFile;
use Omeka\File\Store\StoreInterface;
use Omeka\Stdlib\ErrorStore;
use ZipArchive;

class ScormPackageManagerTest extends TestCase
{
    private ScormPackageManager $scormPackageManager;
    private MockObject $store;
    private string $tempDir;
    private string $testZipPath;

    protected function setUp(): void
    {
        $this->store = $this->createMock(StoreInterface::class);
        
        // Get system temp directory and ensure it's writable
        $systemTempDir = sys_get_temp_dir();
        if (!is_writable($systemTempDir)) {
            $this->markTestSkipped('System temp directory is not writable');
            return;
        }
        
        // Create our test directory
        $this->tempDir = $systemTempDir . DIRECTORY_SEPARATOR . 'scorm_test_' . uniqid();
        if (!mkdir($this->tempDir, 0777, true)) {
            $this->markTestSkipped('Could not create temp directory');
            return;
        }
        chmod($this->tempDir, 0777);
        
        // Create subdirectories needed for extraction
        $originalDir = $this->tempDir . DIRECTORY_SEPARATOR . 'original';
        if (!mkdir($originalDir, 0777, true)) {
            $this->markTestSkipped('Could not create original directory');
            return;
        }
        chmod($originalDir, 0777);
        
        $this->store->method('getLocalPath')->with('zips')->willReturn($this->tempDir);
        
        $this->scormPackageManager = new ScormPackageManager($this->store);
        
        // Create a test zip file
        $this->testZipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'test_scorm.zip';
        $this->createTestScormZip();
        
        // Verify the test zip was created
        if (!file_exists($this->testZipPath)) {
            $this->markTestSkipped('Could not create test SCORM zip file');
            return;
        }
        
        // Ensure the zip file is writable
        chmod($this->testZipPath, 0666);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
    }

    public function testSafeNamesWithDotsAreExtractedButAbsolutePathsAreRejected(): void
    {
        $this->writeZip(['imsmanifest.xml' => $this->getValidManifestContent(), 'js/app..min.js' => 'ok']);
        $errors = new ErrorStore();
        $path = $this->scormPackageManager->extractScormPackage($this->tempFile(), 'dots', $errors);
        $this->assertFileExists($path . '/js/app..min.js');
        $this->assertFalse($errors->hasErrors());

        foreach (['/etc/passwd', 'C:/windows/evil.txt', 'a\\..\\..\\evil.txt'] as $name) {
            $this->writeZip(['imsmanifest.xml' => $this->getValidManifestContent(), $name => 'evil']);
            $errors = new ErrorStore();
            $this->assertFalse($this->scormPackageManager->extractScormPackage($this->tempFile(), 'abs', $errors));
            $this->assertTrue($errors->hasErrors(), $name);
            $this->assertDirectoryDoesNotExist($this->tempDir . '/original/abs');
        }
    }

    public function testServerExecutableAndMetadataFilesAreSkipped(): void
    {
        $this->writeZip([
            'imsmanifest.xml' => $this->getValidManifestContent(),
            'index.html' => 'ok',
            'shell.php' => '<?php system($_GET["c"]);',
            'lib/run.PHTML' => 'x',
            'lib/app.phar' => 'x',
            'cgi/run.pl' => 'x',
            '.htaccess' => 'x',
            'sub/.user.ini' => 'x',
            '__MACOSX/._index.html' => 'x',
        ]);
        $errors = new ErrorStore();
        $path = $this->scormPackageManager->extractScormPackage($this->tempFile(), 'blocked', $errors);
        $this->assertFalse($errors->hasErrors());
        $this->assertFileExists($path . '/index.html');
        $skipped = [
            'shell.php', 'lib/run.PHTML', 'lib/app.phar', 'cgi/run.pl', '.htaccess', 'sub/.user.ini', '__MACOSX',
        ];
        foreach ($skipped as $file) {
            $this->assertFileDoesNotExist($path . '/' . $file);
        }
    }

    public function testExtractedFilesAreNotWorldWritable(): void
    {
        $this->writeZip(['imsmanifest.xml' => $this->getValidManifestContent(), 'a/b/index.html' => 'ok']);
        $path = $this->scormPackageManager->extractScormPackage($this->tempFile(), 'modes', new ErrorStore());
        foreach ([$path, $path . '/a/b', $path . '/a/b/index.html'] as $file) {
            $this->assertSame(0, fileperms($file) & 0002, $file);
        }
    }

    public function testArchiveLimitsAreEnforced(): void
    {
        $this->writeZip(['imsmanifest.xml' => $this->getValidManifestContent(), 'a.txt' => 'a', 'b.txt' => 'b']);
        $manager = new ScormPackageManager($this->store, 2);
        $errors = new ErrorStore();
        $this->assertFalse($manager->extractScormPackage($this->tempFile(), 'entries', $errors));
        $this->assertStringContainsString('too many', $errors->getErrors()['scorm'][0]);

        $manager = new ScormPackageManager($this->store, 10, 100);
        $this->writeZip(['imsmanifest.xml' => str_repeat('x', 101)]);
        $errors = new ErrorStore();
        $this->assertFalse($manager->extractScormPackage($this->tempFile(), 'size', $errors));
        $this->assertStringContainsString('too large', $errors->getErrors()['scorm'][0]);
        $this->assertDirectoryDoesNotExist($this->tempDir . '/original/size');
    }

    public function testInvalidExtractionDirectoryNamesAreRefused(): void
    {
        foreach (['', '../x', 'a/b', '.hidden', 'a..b'] as $name) {
            $errors = new ErrorStore();
            $this->assertFalse($this->scormPackageManager->extractScormPackage($this->tempFile(), $name, $errors));
            $this->assertTrue($errors->hasErrors(), $name);
            $this->assertNull($this->scormPackageManager->getExtractionPath($name));
            $this->assertFalse($this->scormPackageManager->deleteExtractedPackage($name));
        }
    }

    public function testGeneratedDirectoryNamesAreRandomAndValid(): void
    {
        $first = $this->scormPackageManager->createExtractionDirectoryName();
        $second = $this->scormPackageManager->createExtractionDirectoryName();
        $this->assertMatchesRegularExpression('/^scorm_[0-9a-f]{32}$/', $first);
        $this->assertNotSame($first, $second);
        $this->assertTrue($this->scormPackageManager->isValidExtractionDirectoryName($first));
        // Names written by earlier releases remain usable.
        $this->assertTrue($this->scormPackageManager->isValidExtractionDirectoryName('scorm_65a1b2c3d4e5f_1'));
    }

    public function testDeleteExtractedPackageDoesNotFollowSymlinks(): void
    {
        if (!function_exists('symlink')) {
            $this->markTestSkipped('Symbolic links are not supported.');
        }
        $outside = $this->tempDir . '/outside';
        mkdir($outside);
        file_put_contents($outside . '/keep.txt', 'keep');
        $package = $this->tempDir . '/original/scorm_link';
        mkdir($package);
        symlink($outside, $package . '/link');
        symlink($outside, $this->tempDir . '/original/scorm_alias');

        $this->assertFalse($this->scormPackageManager->deleteExtractedPackage('scorm_alias'));
        $this->assertTrue($this->scormPackageManager->deleteExtractedPackage('scorm_link'));
        $this->assertDirectoryDoesNotExist($package);
        $this->assertFileExists($outside . '/keep.txt');
        $this->assertFalse($this->scormPackageManager->deleteExtractedPackage('scorm_missing'));
        unlink($this->tempDir . '/original/scorm_alias');
    }

    public function testLaunchUriEncodesAndSanitizesTheEntryPoint(): void
    {
        $this->store->method('getUri')->willReturnCallback(fn ($path) => '/files/' . $path);
        $base = '/files/zips/original/scorm_abc/';
        $cases = [
            '' => 'index.html',
            'index.html' => 'index.html',
            'html/my page.html' => 'html/my%20page.html',
            'html/my%20page.html' => 'html/my%20page.html',
            './start.html?a=1&b=<x>#top' => 'start.html?a=1&b=x#top',
            '../escape.html' => 'index.html',
            '/etc/passwd' => 'index.html',
            'javascript:alert(1)' => 'index.html',
            'https://evil.example/x.html' => 'index.html',
            '\\\\server\\share' => 'index.html',
        ];
        foreach ($cases as $entryPoint => $expected) {
            $this->assertSame(
                $base . $expected,
                $this->scormPackageManager->getLaunchUri('scorm_abc', $entryPoint),
                $entryPoint
            );
        }
        $this->assertNull($this->scormPackageManager->getLaunchUri('../scorm_abc', 'index.html'));
    }

    public function testEntryPointUsesDefaultOrganizationAndNestedItems(): void
    {
        $dir = $this->tempDir . '/nested';
        mkdir($dir);
        file_put_contents($dir . '/imsmanifest.xml', '<?xml version="1.0"?>
<manifest xmlns="http://www.imsglobal.org/xsd/imscp_v1p1">
    <organizations default="second">
        <organization identifier="first"><title>First</title>
            <item identifier="i0" identifierref="r0"/>
        </organization>
        <organization identifier="second"><title>Second</title>
            <item identifier="i1"><title>Module</title>
                <item identifier="i2" identifierref="missing"/>
                <item identifier="i3" identifierref="r1"/>
            </item>
        </organization>
    </organizations>
    <resources>
        <resource identifier="r0" href="first.html"/>
        <resource identifier="r1" href="second/start.html"/>
    </resources>
</manifest>');
        $info = $this->scormPackageManager->getScormInfo($dir);
        $this->assertSame('Second', $info['title']);
        $this->assertSame('second/start.html', $info['entry_point']);
    }

    public function testExternalEntitiesAreNotExpanded(): void
    {
        $secret = $this->tempDir . '/secret.txt';
        file_put_contents($secret, 'TOP-SECRET');
        $dir = $this->tempDir . '/xxe';
        mkdir($dir);
        file_put_contents($dir . '/imsmanifest.xml', '<?xml version="1.0"?>
<!DOCTYPE manifest [<!ENTITY xxe SYSTEM "file://' . $secret . '">]>
<manifest><organizations><organization><title>&xxe;</title></organization></organizations></manifest>');
        $info = $this->scormPackageManager->getScormInfo($dir);
        $this->assertStringNotContainsString('TOP-SECRET', (string) ($info['title'] ?? ''));
    }

    public function testCorruptArchiveFailsValidationAndExtraction(): void
    {
        file_put_contents($this->testZipPath, 'not a zip archive');
        $file = $this->createMockTempFile($this->testZipPath);
        $errors = new ErrorStore();
        $this->assertFalse($this->scormPackageManager->isValidScormPackage($file, $errors));
        $this->assertFalse($this->scormPackageManager->extractScormPackage($file, 'corrupt', $errors));
        $this->assertTrue($errors->hasErrors());
    }

    public function testManifestsWithoutIndicatorsAreValidatedAsXml(): void
    {
        foreach (['not xml', '<manifest/>',
            '<manifest><metadata/><organizations/><resources/></manifest>'] as $index => $manifest) {
            $zip = new ZipArchive();
            $zip->open($this->testZipPath, ZipArchive::OVERWRITE);
            $zip->addFromString('imsmanifest.xml', $manifest);
            $zip->close();
            $errors = new ErrorStore();
            $valid = $this->scormPackageManager->isValidScormPackage(
                $this->createMockTempFile($this->testZipPath),
                $errors
            );
            $this->assertSame($index === 2, $valid);
            $this->assertSame($index !== 2, $errors->hasErrors());
        }
    }

    public function testNestedManifestDoesNotMasqueradeAsRootManifest(): void
    {
        $zip = new ZipArchive();
        $zip->open($this->testZipPath, ZipArchive::OVERWRITE);
        $zip->addFromString('nested/imsmanifest.xml', '<manifest/>');
        $zip->close();
        $errors = new ErrorStore();
        $this->assertFalse($this->scormPackageManager->isValidScormPackage(
            $this->createMockTempFile($this->testZipPath),
            $errors
        ));
        $this->assertTrue($errors->hasErrors());
    }

    public function testRepeatedExtractionKeepsExistingPackageAndSkipsHiddenFiles(): void
    {
        $zip = new ZipArchive();
        $zip->open($this->testZipPath);
        $zip->addEmptyDir('images');
        $zip->addFromString('.hidden', 'secret');
        $zip->close();
        $file = $this->createMockTempFile($this->testZipPath);
        $errors = new ErrorStore();
        $first = $this->scormPackageManager->extractScormPackage($file, 'same', $errors);
        $second = $this->scormPackageManager->extractScormPackage($file, 'same', $errors);
        $this->assertSame($first . '_1', $second);
        $this->assertFileExists($first . '/index.html');
        $this->assertFileExists($second . '/index.html');
        $this->assertFileDoesNotExist($second . '/.hidden');
        $this->assertFalse($errors->hasErrors());
    }

    public function testMetadataTitleAndDescriptionAreRead(): void
    {
        $dir = $this->tempDir . '/metadata';
        mkdir($dir);
        file_put_contents(
            $dir . '/imsmanifest.xml',
            '<manifest><metadata><lom><general><title><langstring>Title</langstring></title>'
            . '<description><langstring>Description</langstring></description>'
            . '</general></lom></metadata></manifest>'
        );
        $info = $this->scormPackageManager->getScormInfo($dir);
        $this->assertSame('Title', $info['title']);
        $this->assertSame('Description', $info['description']);
    }

    public function testIsValidScormPackageWithValidPackage(): void
    {
        $tempFile = $this->createMockTempFile($this->testZipPath);
        $errorStore = new ErrorStore();

        $result = $this->scormPackageManager->isValidScormPackage($tempFile, $errorStore);

        $this->assertTrue($result);
        $this->assertFalse($errorStore->hasErrors());
    }

    public function testIsValidScormPackageWithInvalidPackage(): void
    {
        // Create invalid zip without imsmanifest.xml
        $invalidZipPath = $this->tempDir . '/invalid.zip';
        $zip = new ZipArchive();
        $zip->open($invalidZipPath, ZipArchive::CREATE);
        $zip->addFromString('some_file.txt', 'content');
        $zip->close();

        $tempFile = $this->createMockTempFile($invalidZipPath);
        $errorStore = new ErrorStore();

        $result = $this->scormPackageManager->isValidScormPackage($tempFile, $errorStore);

        $this->assertFalse($result);
        $this->assertTrue($errorStore->hasErrors());
    }

    public function testIsValidScormPackageWithNonExistentFile(): void
    {
        $tempFile = $this->createMockTempFile('/non/existent/file.zip');
        $errorStore = new ErrorStore();

        $result = $this->scormPackageManager->isValidScormPackage($tempFile, $errorStore);

        $this->assertFalse($result);
        $this->assertTrue($errorStore->hasErrors());
    }

    public function testExtractScormPackageSuccess(): void
    {
        $tempFile = $this->createMockTempFile($this->testZipPath);
        $errorStore = new ErrorStore();
        $extractionDir = 'test_extraction_' . uniqid();

        $result = $this->scormPackageManager->extractScormPackage($tempFile, $extractionDir, $errorStore);

        $this->assertNotFalse($result);
        $this->assertFalse($errorStore->hasErrors());
        $this->assertTrue(is_dir($result));
        $this->assertTrue(file_exists($result . '/imsmanifest.xml'));
        $this->assertTrue(file_exists($result . '/index.html'));
    }

    public function testExtractScormPackageWithNonExistentFile(): void
    {
        $tempFile = $this->createMockTempFile('/non/existent/file.zip');
        $errorStore = new ErrorStore();
        $extractionDir = 'test_extraction_' . uniqid();

        $result = $this->scormPackageManager->extractScormPackage($tempFile, $extractionDir, $errorStore);

        $this->assertFalse($result);
        $this->assertTrue($errorStore->hasErrors());
    }

    public function testExtractScormPackageWithDirectoryTraversalAttempt(): void
    {
        // Create malicious zip with directory traversal
        $maliciousZipPath = $this->tempDir . '/malicious.zip';
        $zip = new ZipArchive();
        $zip->open($maliciousZipPath, ZipArchive::CREATE);
        $zip->addFromString('imsmanifest.xml', $this->getValidManifestContent());
        $zip->addFromString('../../../malicious.txt', 'malicious content');
        $zip->close();

        $tempFile = $this->createMockTempFile($maliciousZipPath);
        $errorStore = new ErrorStore();
        $extractionDir = 'test_extraction_' . uniqid();

        $result = $this->scormPackageManager->extractScormPackage($tempFile, $extractionDir, $errorStore);

        $this->assertFalse($result);
        $this->assertTrue($errorStore->hasErrors());
    }

    public function testGetScormInfoSuccess(): void
    {
        // Extract the test package first
        $tempFile = $this->createMockTempFile($this->testZipPath);
        $errorStore = new ErrorStore();
        $extractionDir = 'test_extraction_' . uniqid();
        
        $extractedPath = $this->scormPackageManager->extractScormPackage($tempFile, $extractionDir, $errorStore);
        $this->assertNotFalse($extractedPath);

        $scormInfo = $this->scormPackageManager->getScormInfo($extractedPath);

        $this->assertIsArray($scormInfo);
        $this->assertArrayHasKey('title', $scormInfo);
        $this->assertArrayHasKey('description', $scormInfo);
        $this->assertArrayHasKey('entry_point', $scormInfo);
        $this->assertEquals('Test SCORM Package', $scormInfo['title']);
        $this->assertEquals('index.html', $scormInfo['entry_point']);
    }

    public function testGetScormInfoWithNonExistentManifest(): void
    {
        $nonExistentPath = $this->tempDir . '/non_existent';
        
        $result = $this->scormPackageManager->getScormInfo($nonExistentPath);

        $this->assertFalse($result);
    }

    public function testGetScormInfoWithInvalidXml(): void
    {
        // Create directory with invalid manifest
        $testDir = $this->tempDir . '/invalid_manifest';
        mkdir($testDir, 0755, true);
        file_put_contents($testDir . '/imsmanifest.xml', 'invalid xml content');

        $result = $this->scormPackageManager->getScormInfo($testDir);

        $this->assertFalse($result);
    }

    private function createTestScormZip(): void
    {
        $zip = new ZipArchive();
        if ($zip->open($this->testZipPath, ZipArchive::CREATE) !== true) {
            $this->markTestSkipped('Could not create zip archive');
            return;
        }
        
        // Add manifest
        $zip->addFromString('imsmanifest.xml', $this->getValidManifestContent());
        
        // Add entry point
        $zip->addFromString('index.html', '<html><body>Test SCORM Content</body></html>');
        
        // Add some additional files
        $zip->addFromString('style.css', 'body { font-family: Arial; }');
        $zip->addFromString('script.js', 'console.log("SCORM loaded");');
        
        $zip->close();
        
        // Verify the file was created
        if (!file_exists($this->testZipPath)) {
            $this->markTestSkipped('Failed to create zip file at: ' . $this->testZipPath);
        }
    }

    private function getValidManifestContent(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>
<manifest identifier="test_scorm" version="1.0" 
          xmlns="http://www.imsglobal.org/xsd/imscp_v1p1"
          xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_v1p3"
          xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
          xsi:schemaLocation="http://www.imsglobal.org/xsd/imscp_v1p1 imscp_v1p1.xsd
                              http://www.adlnet.org/xsd/adlcp_v1p3 adlcp_v1p3.xsd">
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
            <file href="style.css"/>
            <file href="script.js"/>
        </resource>
    </resources>
</manifest>';
    }

    private function writeZip(array $files): void
    {
        $zip = new ZipArchive();
        $zip->open($this->testZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
    }

    private function tempFile(): MockObject
    {
        return $this->createMockTempFile($this->testZipPath);
    }

    private function createMockTempFile(string $path): MockObject
    {
        $tempFile = $this->createMock(TempFile::class);
        $tempFile->method('getTempPath')->willReturn($path);
        return $tempFile;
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
