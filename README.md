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

- **Learning Object Ingester**: Validates the SCORM manifest before extracting a package.
- **Package Extraction**: Unzips the learning object package into a designated directory on the server and stores its location for later access.
- **Learning Object Renderer**: Provides a media renderer that displays a predefined thumbnail image for learning objects.
- **Interactive Viewing**: Offers two icons on the thumbnail:
    - **Download**: Allows users to download the original learning object package.
    - **Visualize**: Enables visualization of the learning object directly within the web browser, either embedded in an iframe on the same page or opened in a new browser tab.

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
4.  **Configure the Module**: After installation, you may need to configure the module settings under "Modules" -> "Learning Objects Adapter" -> "Configure" to activate the module.

## Requirements

- Omeka S 4.x
- PHP 8.3+

> Omeka S checks `omeka_version_constraint` when it discovers a module, but it does
> not check the module's PHP requirement when installing from a ZIP. Upgrade PHP
> before installing or activating this module.

## Coverage

Run `make test-coverage` with PCOV or Xdebug enabled. CI measures `Module.php` and all PHP files in `src/`, requires at least 90% line coverage, and uploads the Clover report to Codecov using GitHub OIDC. Codecov requires 90% for both project and patch coverage.
