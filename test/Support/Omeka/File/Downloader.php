<?php
namespace Omeka\File;

use Omeka\Stdlib\ErrorStore;

abstract class Downloader
{
    abstract public function download($uri, ?ErrorStore $errorStore = null);
}
