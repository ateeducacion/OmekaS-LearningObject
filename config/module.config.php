<?php
declare(strict_types=1);

namespace LearningObjectAdapter;

return [
    'view_helpers' => [
        'invokables' => [
            // Omeka core registers "thumbnail" as an invokable. Replacing that
            // entry with the service name below makes it an alias, so the
            // module helper (which falls back to the core one) is used.
            'thumbnail' => 'mediaThumbnail',
            'formatFileSize' => View\Helper\FormatFileSize::class,
        ],
        'factories' => [
            'mediaThumbnail' => Service\ViewHelper\MediaThumbnailFactory::class,
        ],
    ],
    'view_manager' => [
        'template_path_stack' => [
            dirname(__DIR__) . '/view',
        ],
    ],
    'translator' => [
        'translation_file_patterns' => [
            [
                'type' => 'gettext',
                'base_dir' => dirname(__DIR__) . '/language',
                'pattern' => '%s.mo',
                'text_domain' => null,
            ],
        ],
    ],
    'service_manager' => [
        'factories' => [
            Service\ScormPackageManager::class => Service\ScormPackageManagerFactory::class,
        ],
    ],
    'media_ingesters' => [
        'factories' => [
            'LearningObject' => Media\Ingester\LearningObjectFactory::class,
        ],
    ],
    'media_renderers' => [
        'factories' => [
            'LearningObject' => Media\Renderer\LearningObjectFactory::class,
        ],
    ],
    'learning_object_adapter' => [
        // Override in config/local.config.php to accept larger packages.
        'package_limits' => [
            'max_entries' => Service\ScormPackageManager::DEFAULT_MAX_ENTRIES,
            'max_uncompressed_bytes' => Service\ScormPackageManager::DEFAULT_MAX_UNCOMPRESSED_BYTES,
        ],
    ],
    'LearningObjectAdapter' => [
        'settings' => [
            'activate_LearningObjectAdapter' => true,
        ],
    ],
];
