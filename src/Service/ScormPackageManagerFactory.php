<?php
declare(strict_types=1);

namespace LearningObjectAdapter\Service;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

class ScormPackageManagerFactory implements FactoryInterface
{
    /**
     * Create the SCORM package manager.
     *
     * The archive limits can be changed in a local config file, for example
     * config/local.config.php, under ['learning_object_adapter']['package_limits'].
     */
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null)
    {
        $config = $container->has('Config') ? $container->get('Config') : [];
        $limits = $config['learning_object_adapter']['package_limits'] ?? [];
        return new ScormPackageManager(
            $container->get('Omeka\File\Store'),
            (int) ($limits['max_entries'] ?? ScormPackageManager::DEFAULT_MAX_ENTRIES),
            (int) ($limits['max_uncompressed_bytes'] ?? ScormPackageManager::DEFAULT_MAX_UNCOMPRESSED_BYTES)
        );
    }
}
