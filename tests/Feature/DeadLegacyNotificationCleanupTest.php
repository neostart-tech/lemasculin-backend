<?php

namespace Tests\Feature;

use Tests\TestCase;

class DeadLegacyNotificationCleanupTest extends TestCase
{
    /**
     * @return array<int, string>
     */
    private function removedNotifications(): array
    {
        return [
            'CommandeTermineeNotification',
            'NewClientNotification',
            'NouvelleReservationNotification',
            'PaymentOverdueNotification',
            'PaymentReceivedNotification',
            'ReservationTermineeNotification',
            'StockLowNotification',
        ];
    }

    public function test_dead_legacy_notification_files_are_absent(): void
    {
        foreach (
            $this->removedNotifications()
            as $className
        ) {
            $this->assertFileDoesNotExist(
                app_path(
                    'Notifications/'
                    .$className
                    .'.php'
                )
            );
        }
    }

    public function test_runtime_code_has_no_reference_to_removed_notifications(): void
    {
        $roots = [
            app_path(),
            base_path('routes'),
        ];

        foreach (
            $this->removedNotifications()
            as $className
        ) {
            foreach ($roots as $root) {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator(
                        $root,
                        \FilesystemIterator::SKIP_DOTS
                    )
                );

                foreach ($iterator as $file) {
                    if (
                        !$file->isFile()
                        || $file->getExtension() !== 'php'
                        || str_contains(
                            $file->getFilename(),
                            '.before-'
                        )
                    ) {
                        continue;
                    }

                    $source = file_get_contents(
                        $file->getPathname()
                    );

                    $this->assertIsString($source);

                    $this->assertStringNotContainsString(
                        $className,
                        $source,
                        $className
                            .' is still referenced by runtime file '
                            .$file->getPathname()
                    );
                }
            }
        }
    }

    public function test_no_laravel_scaffold_placeholder_remains_in_live_notifications(): void
    {
        $directory = app_path('Notifications');

        foreach (
            glob($directory.'/*.php') ?: []
            as $file
        ) {
            if (str_contains($file, '.before-')) {
                continue;
            }

            $source = file_get_contents($file);

            $this->assertIsString($source);

            $this->assertStringNotContainsString(
                'The introduction to the notification.',
                $source
            );

            $this->assertStringNotContainsString(
                'Notification Action',
                $source
            );

            $this->assertStringNotContainsString(
                'Thank you for using our application!',
                $source
            );
        }
    }
}
