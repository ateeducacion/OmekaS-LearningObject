<?php
declare(strict_types=1);

namespace LearningObjectAdapter\Service;

use Omeka\File\Store\StoreInterface;
use Omeka\File\TempFile;
use Omeka\Stdlib\ErrorStore;
use SimpleXMLElement;
use ZipArchive;

/**
 * Validates, extracts, describes and deletes SCORM packages.
 *
 * Packages are extracted below the local "zips/original" storage prefix, which
 * the web server publishes, so every archive member is treated as untrusted.
 */
class ScormPackageManager
{
    /** Storage prefix, relative to the file store, of extracted packages. */
    public const STORAGE_PREFIX = 'zips/original';

    /** Prefix of the directories created for new packages. */
    public const DIRECTORY_PREFIX = 'scorm_';

    /** Default maximum number of archive members. */
    public const DEFAULT_MAX_ENTRIES = 20000;

    /** Default maximum total uncompressed size: 2 GiB. */
    public const DEFAULT_MAX_UNCOMPRESSED_BYTES = 2147483648;

    private const DIRECTORY_MODE = 0755;
    private const FILE_MODE = 0644;

    /**
     * Server-side executable or configuration files never belong in a SCORM
     * package and would be published inside the web root, so they are skipped.
     */
    private const BLOCKED_EXTENSIONS_PATTERN = '/\.('
        . 'php\d*|phtml|pht|phps|phar|cgi|pl|py|rb|sh|bash|asp|aspx|ashx|jsp|jspx|shtml|htaccess|htpasswd|user\.ini'
        . ')$/i';

    /** Extraction directory names: generated ones and those of earlier releases. */
    private const DIRECTORY_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/';

    private const SCORM_INDICATORS = ['adlcp:', 'schemaversion', 'scorm', 'sco', 'asset'];

    private string $basePath;

    public function __construct(
        private StoreInterface $store,
        private int $maxEntries = self::DEFAULT_MAX_ENTRIES,
        private int $maxUncompressedBytes = self::DEFAULT_MAX_UNCOMPRESSED_BYTES
    ) {
        $this->basePath = rtrim($store->getLocalPath('zips'), '/');
    }

    /**
     * Check that the file is a ZIP with a SCORM manifest at its root.
     */
    public function isValidScormPackage(TempFile $tempFile, ErrorStore $errorStore): bool
    {
        $zipPath = $tempFile->getTempPath();
        if (!is_file($zipPath)) {
            $errorStore->addError('scorm', 'Uploaded file does not exist.'); // @translate
            return false;
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            $errorStore->addError('scorm', 'Could not open zip file.'); // @translate
            return false;
        }
        $hasManifest = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (basename((string) $zip->getNameIndex($i)) === 'imsmanifest.xml') {
                $hasManifest = true;
                break;
            }
        }
        $manifestContent = $hasManifest ? $zip->getFromName('imsmanifest.xml') : false;
        $zip->close();

        if (!$hasManifest) {
            $errorStore->addError('scorm', 'Invalid SCORM package: missing imsmanifest.xml file.'); // @translate
            return false;
        }
        if ($manifestContent === false) {
            $errorStore->addError('scorm', 'Could not read imsmanifest.xml content.'); // @translate
            return false;
        }

        return $this->validateManifestContent($manifestContent, $errorStore);
    }

    /**
     * Accept a manifest that mentions SCORM, or that at least has the IMS
     * content packaging structure.
     */
    private function validateManifestContent(string $manifestContent, ErrorStore $errorStore): bool
    {
        foreach (self::SCORM_INDICATORS as $indicator) {
            if (stripos($manifestContent, $indicator) !== false) {
                return true;
            }
        }

        $xml = $this->loadXml($manifestContent);
        if ($xml === null) {
            $errorStore->addError('scorm', 'Invalid XML in imsmanifest.xml file.'); // @translate
            return false;
        }
        if (!isset($xml->metadata) || !isset($xml->organizations) || !isset($xml->resources)) {
            $errorStore->addError('scorm', 'Missing required manifest elements.'); // @translate
            return false;
        }
        return true;
    }

    /**
     * Generate an unguessable name for a new extraction directory.
     *
     * Extracted files are served without Omeka's access control, so the name
     * must not be predictable from the upload time.
     */
    public function createExtractionDirectoryName(): string
    {
        return self::DIRECTORY_PREFIX . bin2hex(random_bytes(16));
    }

    /**
     * Whether a stored extraction directory name is safe to use in paths and URLs.
     */
    public function isValidExtractionDirectoryName(string $name): bool
    {
        return (bool) preg_match(self::DIRECTORY_NAME_PATTERN, $name) && strpos($name, '..') === false;
    }

    /**
     * Extract a SCORM package into a new directory below zips/original.
     *
     * @return string|false Absolute path of the extracted directory, whose
     *   basename may differ from $extractionDir when that name is taken.
     */
    public function extractScormPackage(TempFile $tempFile, string $extractionDir, ErrorStore $errorStore)
    {
        $zipPath = $tempFile->getTempPath();
        if (!is_file($zipPath)) {
            $errorStore->addError('scorm', 'Source zip file does not exist.'); // @translate
            return false;
        }
        if (!$this->isValidExtractionDirectoryName($extractionDir)) {
            $errorStore->addError('scorm', 'Invalid extraction directory name.'); // @translate
            return false;
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            $errorStore->addError('scorm', 'Could not open zip file for extraction.'); // @translate
            return false;
        }

        $extractPath = $this->generateUniqueDirectory($this->basePath . '/original/' . $extractionDir);
        if (!$this->createDirectory($extractPath)) {
            $zip->close();
            $errorStore->addError('scorm', 'Could not create extraction directory.'); // @translate
            return false;
        }

        $extracted = $this->checkArchiveLimits($zip, $errorStore)
            && $this->secureExtraction($zip, $extractPath, $errorStore);
        $zip->close();

        if (!$extracted) {
            $this->removeDirectory($extractPath);
            return false;
        }
        return $extractPath;
    }

    /**
     * Reject archives whose declared size or member count exceeds the limits.
     */
    private function checkArchiveLimits(ZipArchive $zip, ErrorStore $errorStore): bool
    {
        if ($zip->numFiles > $this->maxEntries) {
            $errorStore->addError('scorm', 'The package contains too many files.'); // @translate
            return false;
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $total += is_array($stat) ? (int) $stat['size'] : 0;
            if ($total > $this->maxUncompressedBytes) {
                $errorStore->addError('scorm', 'The uncompressed package is too large.'); // @translate
                return false;
            }
        }
        return true;
    }

    /**
     * Extract members one by one, refusing paths that leave the target
     * directory and skipping hidden and server-executable files.
     */
    private function secureExtraction(ZipArchive $zip, string $extractPath, ErrorStore $errorStore): bool
    {
        $root = realpath($extractPath);
        if ($root === false) {
            $errorStore->addError('scorm', 'Invalid extraction path.'); // @translate
            return false;
        }

        $written = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $relativePath = $this->normalizeMemberPath((string) $zip->getNameIndex($i));
            if ($relativePath === null) {
                $errorStore->addError(
                    'scorm',
                    'Security violation: attempted directory traversal in zip file.' // @translate
                );
                return false;
            }
            if ($relativePath === '' || substr($relativePath, -1) === '/' || $this->isSkippedMember($relativePath)) {
                continue;
            }

            $targetPath = $root . '/' . $relativePath;
            $targetDir = dirname($targetPath);
            if (!is_dir($targetDir) && !$this->createDirectory($targetDir)) {
                $errorStore->addError('scorm', 'Could not create a package directory.'); // @translate
                return false;
            }
            $realTargetDir = realpath($targetDir);
            if ($realTargetDir === false
                || ($realTargetDir !== $root && strpos($realTargetDir, $root . '/') !== 0)
                || is_link($targetPath)
            ) {
                $errorStore->addError(
                    'scorm',
                    'Security violation: attempted to extract outside target directory.' // @translate
                );
                return false;
            }

            $copied = $this->copyMember($zip, $i, $targetPath, $this->maxUncompressedBytes - $written);
            if ($copied === null) {
                $errorStore->addError('scorm', 'Could not extract a file from the package.'); // @translate
                return false;
            }
            $written += $copied;
            if ($written > $this->maxUncompressedBytes) {
                $errorStore->addError('scorm', 'The uncompressed package is too large.'); // @translate
                return false;
            }
        }
        return true;
    }

    /**
     * Return a member path relative to the package root, or null when it is
     * absolute or contains a parent-directory segment.
     */
    private function normalizeMemberPath(string $name): ?string
    {
        $name = str_replace('\\', '/', $name);
        if (strpos($name, "\0") !== false || preg_match('#^(/|[A-Za-z]:)#', $name)) {
            return null;
        }
        $segments = [];
        foreach (explode('/', $name) as $segment) {
            if ($segment === '..') {
                return null;
            }
            if ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }
        return implode('/', $segments) . (substr($name, -1) === '/' && $segments ? '/' : '');
    }

    private function isSkippedMember(string $relativePath): bool
    {
        foreach (explode('/', $relativePath) as $segment) {
            // Hidden files, macOS resource forks and VCS metadata.
            if ($segment[0] === '.' || $segment === '__MACOSX') {
                return true;
            }
        }
        return (bool) preg_match(self::BLOCKED_EXTENSIONS_PATTERN, $relativePath);
    }

    /**
     * Stream one member to disk without loading it in memory.
     *
     * @return int|null Bytes written, or null on failure or when more than
     *   $remaining bytes would be written.
     */
    private function copyMember(ZipArchive $zip, int $index, string $targetPath, int $remaining): ?int
    {
        $source = $zip->getStreamIndex($index);
        if ($source === false) {
            return null;
        }
        $target = fopen($targetPath, 'xb');
        if ($target === false) {
            fclose($source);
            return null;
        }
        $copied = stream_copy_to_stream($source, $target, $remaining + 1);
        fclose($source);
        fclose($target);
        if ($copied === false || $copied > $remaining) {
            return null;
        }
        chmod($targetPath, self::FILE_MODE);
        return $copied;
    }

    private function createDirectory(string $path): bool
    {
        if (is_dir($path)) {
            return true;
        }
        // Concurrent extractions may create the same parent directory.
        return @mkdir($path, self::DIRECTORY_MODE, true) || is_dir($path);
    }

    private function generateUniqueDirectory(string $basePath): string
    {
        $counter = 1;
        $newPath = $basePath;
        while (file_exists($newPath)) {
            $newPath = $basePath . '_' . $counter++;
        }
        return $newPath;
    }

    /**
     * Absolute path of an extraction directory, or null for an unsafe name.
     */
    public function getExtractionPath(string $extractionDir): ?string
    {
        return $this->isValidExtractionDirectoryName($extractionDir)
            ? $this->basePath . '/original/' . $extractionDir
            : null;
    }

    /**
     * Delete an extracted package. Unsafe names are refused.
     */
    public function deleteExtractedPackage(string $extractionDir): bool
    {
        $path = $this->getExtractionPath($extractionDir);
        if ($path === null || is_link($path) || !is_dir($path)) {
            return false;
        }
        return $this->removeDirectory($path);
    }

    /**
     * Remove a directory tree without following symbolic links.
     */
    private function removeDirectory(string $dir): bool
    {
        if (is_link($dir) || !is_dir($dir)) {
            return false;
        }
        $removed = true;
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $file) {
            $path = $dir . '/' . $file;
            if (is_dir($path) && !is_link($path)) {
                $removed = $this->removeDirectory($path) && $removed;
            } else {
                $removed = unlink($path) && $removed;
            }
        }
        return rmdir($dir) && $removed;
    }

    /**
     * Public URI of a package's launch file, or null when it cannot be served.
     */
    public function getLaunchUri(string $extractionDir, string $entryPoint = ''): ?string
    {
        if (!$this->isValidExtractionDirectoryName($extractionDir)) {
            return null;
        }
        $launchPath = $this->encodeEntryPoint($entryPoint) ?? 'index.html';
        return $this->store->getUri(self::STORAGE_PREFIX . '/' . $extractionDir . '/' . $launchPath);
    }

    /**
     * URL-encode a relative manifest href, or return null when it is empty,
     * absolute or escapes the package directory.
     */
    private function encodeEntryPoint(string $entryPoint): ?string
    {
        $entryPoint = trim($entryPoint);
        if ($entryPoint === '' || preg_match('#^([A-Za-z][A-Za-z0-9+.-]*:|/|\\\\)#', $entryPoint)) {
            return null;
        }
        $parts = preg_split('/(?=[?#])/', $entryPoint, 2);
        $path = rawurldecode($parts[0]);
        $suffix = $parts[1] ?? '';
        $normalized = $this->normalizeMemberPath($path);
        if ($normalized === null || $normalized === '') {
            return null;
        }
        $encoded = implode('/', array_map('rawurlencode', explode('/', $normalized)));
        // Keep the query string or fragment, limited to valid URL characters.
        return $encoded . preg_replace('/[^A-Za-z0-9\-._~!$&\'()*+,;=:@\/?#%]/', '', $suffix);
    }

    /**
     * Read title, description, schema version and launch file from the manifest.
     *
     * @return array|false
     */
    public function getScormInfo(string $extractedPath)
    {
        $manifestPath = $extractedPath . '/imsmanifest.xml';
        if (!is_file($manifestPath)) {
            return false;
        }
        $xml = $this->loadXml((string) file_get_contents($manifestPath));
        if ($xml === null) {
            return false;
        }

        $info = [
            'title' => '',
            'description' => '',
            'version' => '',
            'schemaversion' => '',
            'entry_point' => '',
        ];

        if (isset($xml->metadata->lom->general->title->langstring)) {
            $info['title'] = (string) $xml->metadata->lom->general->title->langstring;
        }
        $organization = $this->getDefaultOrganization($xml);
        if ($organization !== null && isset($organization->title)) {
            $info['title'] = (string) $organization->title;
        }
        if (isset($xml->metadata->lom->general->description->langstring)) {
            $info['description'] = (string) $xml->metadata->lom->general->description->langstring;
        }
        if (isset($xml->metadata->schemaversion)) {
            $info['schemaversion'] = (string) $xml->metadata->schemaversion;
        }
        if ($organization !== null) {
            $info['entry_point'] = $this->findEntryPoint($xml, $organization);
        }

        return $info;
    }

    private function getDefaultOrganization(SimpleXMLElement $xml): ?SimpleXMLElement
    {
        if (!isset($xml->organizations->organization)) {
            return null;
        }
        $default = (string) $xml->organizations['default'];
        foreach ($xml->organizations->organization as $organization) {
            if ($default === '' || (string) $organization['identifier'] === $default) {
                return $organization;
            }
        }
        return $xml->organizations->organization[0];
    }

    /**
     * Find the href of the first item, in document order, that references a
     * resource with a launch file.
     */
    private function findEntryPoint(SimpleXMLElement $xml, SimpleXMLElement $parent): string
    {
        foreach ($parent->item as $item) {
            $resourceId = (string) $item['identifierref'];
            if ($resourceId !== '' && isset($xml->resources->resource)) {
                foreach ($xml->resources->resource as $resource) {
                    if ((string) $resource['identifier'] === $resourceId && (string) $resource['href'] !== '') {
                        return (string) $resource['href'];
                    }
                }
            }
            $nested = $this->findEntryPoint($xml, $item);
            if ($nested !== '') {
                return $nested;
            }
        }
        return '';
    }

    /**
     * Parse XML without network access, keeping libxml's error state intact.
     */
    private function loadXml(string $content): ?SimpleXMLElement
    {
        if (trim($content) === '') {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET);
            return $xml === false ? null : $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
