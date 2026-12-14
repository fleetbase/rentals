<?php

namespace Fleetbase\Rentals\Tests\Support;

use Fleetbase\Models\File;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalHandover;
use Fleetbase\Rentals\Services\RentalFiles;
use Illuminate\Container\Container;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Storage;

/**
 * What handover tests share: a storage disk in a temp folder, a URL generator that signs
 * links as the API does, a signature as the console's pad sends it, and an uploaded photo.
 */
class HandoverFixtures
{
    /** Point storage at a fresh temp folder, kept on the test as `disk`. */
    public static function storage(object $test): void
    {
        $container  = Container::getInstance();
        $test->disk = sys_get_temp_dir() . '/rentals-files-' . bin2hex(random_bytes(4));
        $container->make('config')->set([
            'filesystems.default'     => 'files',
            'filesystems.disks.files' => ['driver' => 'local', 'root' => $test->disk, 'serve' => false, 'throw' => true],
            'rentals.documents.disk'  => null,
            'app.key'                 => 'base64:' . base64_encode(str_repeat('a', 32)),
        ]);
        $container->instance('filesystem', new FilesystemManager($container));
        Storage::clearResolvedInstances();

        $routes = new RouteCollection();
        $routes->add((new Route(['GET'], 'rentals/int/v1/rental-files/{file}', []))->name(RentalFiles::ROUTE));
        $routes->refreshNameLookups();
        $url = new UrlGenerator($routes, \Illuminate\Http\Request::create('https://api.example.test/'));
        $url->setKeyResolver(fn () => 'signing-key');
        $container->instance('url', $url);
    }

    public static function cleanUp(object $test): void
    {
        (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($test->disk);
    }

    /** A small PNG data URL, as the console's signature pad sends it. */
    public static function signature(): string
    {
        $image = imagecreatetruecolor(24, 8);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imageline($image, 1, 6, 22, 1, imagecolorallocate($image, 0, 0, 0));
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    }

    /** An uploaded file: a real small JPEG unless other contents are given. */
    public static function upload(string $name = 'scratch.jpg', ?string $contents = null, string $type = 'image/jpeg'): UploadedFile
    {
        if ($contents === null) {
            $image = imagecreatetruecolor(8, 8);
            ob_start();
            imagejpeg($image);
            $contents = (string) ob_get_clean();
        }

        $path = tempnam(sys_get_temp_dir(), 'photo');
        file_put_contents($path, $contents);

        return new UploadedFile($path, $name, $type, null, true);
    }

    /** A photo uploaded to the rental, waiting for its handover. */
    public static function photo(Rental $rental): File
    {
        return app(RentalFiles::class)->storeUpload($rental, static::upload(), RentalHandover::PHOTO_TYPE);
    }

    /** @return array<string, mixed> */
    public static function checkOutInput(array $overrides = []): array
    {
        return array_merge([
            'odometer'           => 12000,
            'fuel_eighths'       => 8,
            'checklist'          => ['Spare tyre' => true, 'Warning triangle' => false, 'Not a company item' => true],
            'notes'              => 'Child seat fitted.',
            'licence_checked'    => true,
            'signer_name'        => 'Katherine Johnson',
            'customer_signature' => static::signature(),
            'staff_signature'    => static::signature(),
            'damages'            => [['area' => 'Rear bumper', 'description' => 'Light scuff', 'severity' => 'minor']],
        ], $overrides);
    }
}
