# Omeka S Learning Object Module

[![codecov](https://codecov.io/gh/ateeducacion/OmekaS-LearningObject/branch/main/graph/badge.svg)](https://codecov.io/gh/ateeducacion/OmekaS-LearningObject)


<a href="https://ateeducacion.github.io/omeka-s-playground/?blueprint=https%3A%2F%2Fraw.githubusercontent.com%2Fateeducacion%2FOmekaS-LearningObject%2Frefs%2Fheads%2Fmain%2Fblueprint.json">
  <img src="https://raw.githubusercontent.com/ateeducacion/OmekaS-LearningObject/refs/heads/main/.github/assets/playground-preview-button.svg" alt="Try Learning Object in your browser" width="224">
</a><br>
<small><a href="https://ateeducacion.github.io/omeka-s-playground/?blueprint=https%3A%2F%2Fraw.githubusercontent.com%2Fateeducacion%2FOmekaS-LearningObject%2Frefs%2Fheads%2Fmain%2Fblueprint.json">Try in your browser</a></small>

This Omeka S module publishes SCORM ZIP packages as media attached to Omeka S items.

## Migrating eXeLearning projects

Open the original `.elp` or `.elpx` project in eXeLearning 4.x and export it as a SCORM ZIP.
Upload the exported ZIP or provide its URL. Renaming a project does not create a SCORM manifest.
Existing eXeLearning media remain viewable without reimporting them.

## Features

- **Learning Object Ingester**: Validates the SCORM manifest before extracting a package,
  by upload or by URL.
- **Safe extraction**: Unzips the package into `files/zips/original/scorm_<random>/`,
  rejecting path traversal and skipping hidden and server-executable files
  (`.php`, `.phtml`, `.phar`, `.htaccess`, CGI scripts...).
- **Learning Object Renderer**: Shows the package title and description with a
  **Launch** link, which opens the package launch file in a new tab, and a **Download**
  link to the original ZIP.
- **Cleanup**: Deletes the extracted files when the media is deleted, including
  when its item is deleted.

## Package limits

Packages are limited to 20,000 files and 2 GiB once uncompressed. Raise or lower
the limits in Omeka's `config/local.config.php`:

```php
'learning_object_adapter' => [
    'package_limits' => [
        'max_entries' => 20000,
        'max_uncompressed_bytes' => 2147483648,
    ],
],
```

PHP's `upload_max_filesize` and `post_max_size` still limit uploads.

## Security notes

Extracted packages are static files that the web server publishes under
`files/zips/original/`, outside Omeka's access control: anyone who knows the URL of
the launch file of a private item can open it. Directory names are random to keep
them unguessable. A package's HTML and JavaScript run on the Omeka origin, so only
let trusted users create media, or serve `files/` from a separate domain.

## Importing packages by URL

Any caller allowed to create media, including REST API clients, CLI commands and
background jobs, can pass this media entry in an item's `o:media` array.

```json
{
    "o:ingester": "LearningObject",
    "ingest_url": "https://example.org/packages/course.zip"
}
```

Use an absolute HTTP or HTTPS URL without embedded credentials. Omit `file_index`.
Omeka downloads the package and applies the same package checks as for uploads.
The stored source and the filename check use `o:source` when it is set, otherwise
the decoded URL path without the query string, so set `o:source` when the URL is
an endpoint such as `download.php?id=1`.

The server fetches the URL itself, so it can reach any host the server can reach,
internal ones included, as Omeka's core `url` ingester does. Restrict who can
create media accordingly. The importing command remains responsible for
scheduling and size limits.

## Installation

1.  **Download the Module**: Download the latest release of the module from the [GitHub releases page](https://github.com/ateeducacion/OmekaS-LearningObject/releases).
2.  **Unzip and Upload**: Unzip the downloaded package and upload the `LearningObjectAdapter` directory to the `modules` directory of your Omeka S installation.
3.  **Enable the Module**:
    *   Log in to your Omeka S administration panel.
    *   Navigate to "Modules" in the left sidebar.
    *   Locate "Learning Objects Adapter" in the list of available modules and click the "Install" button.

## Requirements

- Omeka S 4.x
- PHP 8.3+

> Omeka S checks `omeka_version_constraint` when it discovers a module, but it does
> not check the module's PHP requirement when installing from a ZIP. Upgrade PHP
> before installing or activating this module.

## Development

```bash
composer install
make lint-syntax lint test
make test-coverage   # needs PCOV or Xdebug
```

CI measures `Module.php` and all PHP files in `src/`, requires at least 90% line
coverage, and uploads the Clover report to Codecov using GitHub OIDC. Codecov requires
90% for both project and patch coverage.

## Releasing

1. Make sure CI passes on `main`.
2. Push a semantic version tag (`1.2.3` or `v1.2.3`), or publish a GitHub release
   with a new tag.
3. The release workflow runs the checks, builds `LearningObjectAdapter-1.2.3.zip`
   with the version in `config/module.ini`, verifies its contents with
   `tools/check-package.sh`, and attaches the ZIP and its SHA-256 checksum to the
   release with generated release notes. Tags with a suffix, such as `1.2.3-rc.1`,
   are published as prereleases.

To build and check a package locally:

```bash
make package VERSION=1.2.3
make check-package VERSION=1.2.3
```
