<?php

use Fleetbase\Models\File;
use Fleetbase\Rentals\Http\Controllers\Internal\v1\RenterProfileController;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Fleetbase\Rentals\Services\RenterDocuments;
use Fleetbase\Rentals\Support\Permissions;
use Fleetbase\Rentals\Support\RentalSettings;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;

/** Lets a test decide whether the user may view documents. */
class DocumentPermissions extends Permissions
{
    public function __construct(public bool $allowed = true)
    {
    }

    public function allows(string $permission): bool
    {
        return $this->allowed && $permission === RenterProfileController::VIEW_DOCUMENTS;
    }
}

beforeEach(function () {
    TestDatabase::boot();

    $container  = Container::getInstance();
    $this->disk = sys_get_temp_dir() . '/rentals-documents-' . bin2hex(random_bytes(4));
    $container->make('config')->set([
        'filesystems.default'            => 'documents',
        'filesystems.disks.documents'    => ['driver' => 'local', 'root' => $this->disk, 'serve' => false, 'throw' => true],
        'rentals.documents.disk'         => null,
        'app.key'                        => 'base64:' . base64_encode(str_repeat('a', 32)),
    ]);
    $container->instance('filesystem', new FilesystemManager($container));

    $routes = new RouteCollection();
    $routes->add((new Route(['GET'], 'rentals/int/v1/renter-documents/{file}', []))->name(RenterDocuments::ROUTE));
    $routes->refreshNameLookups();
    $url = new UrlGenerator($routes, Illuminate\Http\Request::create('https://api.example.test/'));
    $url->setKeyResolver(fn () => 'signing-key');
    $container->instance('url', $url);

    $this->permissions = new DocumentPermissions();
    $container->instance(Permissions::class, $this->permissions);

    $this->contact = TestDatabase::contact(['name' => 'Katherine Johnson']);
});

afterEach(function () {
    (new Illuminate\Filesystem\Filesystem())->deleteDirectory($this->disk);
});

function profileResponse(mixed $response): array
{
    if ($response instanceof JsonResponse) {
        return [$response->getStatusCode(), $response->getData(true)];
    }

    return [200, $response->toResponse(request())->getData(true)];
}

function profileCall(string $method, string $action, string $uri, array $input = [], array $parameters = [], array $files = []): array
{
    $request = TestDatabase::request($method, 'rentals/int/v1/' . $uri, $input, $parameters, RenterProfileController::class . '@' . $action);
    foreach ($files as $key => $file) {
        $request->files->set($key, $file);
    }

    $controller = new RenterProfileController();
    $arguments  = array_values($parameters);

    return profileResponse(match ($action) {
        'createRecord', 'bulkDelete' => $controller->{$action}($request),
        'deleteRecord'               => $controller->deleteRecord($parameters['id'], $request),
        default                      => $controller->{$action}($request, ...$arguments),
    });
}

function newProfile(object $test, array $overrides = []): array
{
    return profileCall('POST', 'createRecord', 'renter-profiles', ['rental_renter_profile' => array_merge([
        'contact_uuid'       => $test->contact,
        'licence_number'     => 'S1234567A',
        'licence_country'    => 'sg',
        'licence_class'      => '3',
        'licence_expires_at' => '2030-06-30',
        'date_of_birth'      => '1990-02-01',
        'id_document_type'   => 'passport',
        'id_number'          => 'K98765432',
        'notes'              => 'Prefers automatic',
    ], $overrides)]);
}

/** A one-pixel PNG, as an upload: real image bytes, so the type check sees an image. */
const SCAN_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

function scan(string $name = 'licence.png', ?string $contents = null, string $type = 'image/png'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'scan-');
    file_put_contents($path, $contents ?? base64_decode(SCAN_PNG));

    return new UploadedFile($path, $name, $type, null, true);
}

test('the controller is guarded as the rentals rental-renter-profile resource', function () {
    $controller = new RenterProfileController();

    expect($controller->getService())->toBe('rentals')
        ->and($controller->getPermissionResourceName())->toBe('rental-renter-profile');
});

test('a profile is created for a contact, its identity number encrypted and never sent', function () {
    [$status, $body] = newProfile($this);

    $profile = $body['rental_renter_profile'];
    expect($status)->toBe(200)
        ->and($profile)->toMatchArray([
            'contact_uuid'       => $this->contact,
            'licence_number'     => 'S1234567A',
            'licence_country'    => 'SG',
            'licence_class'      => '3',
            'licence_expires_at' => '2030-06-30',
            'licence_expired'    => false,
            'date_of_birth'      => '1990-02-01',
            'id_document_type'   => 'passport',
            'id_number_masked'   => '•••••5432',
            'has_id_number'      => true,
            'verified'           => false,
            'documents_count'    => 0,
            'can_view_documents' => true,
            'notes'              => 'Prefers automatic',
        ])
        ->and($profile['contact'])->toMatchArray(['name' => 'Katherine Johnson'])
        ->and(json_encode($body))->not->toContain('K98765432')
        ->and(Capsule::table('rental_renter_profiles')->value('id_number'))->not->toContain('K98765432')
        ->and(RentalRenterProfile::query()->first()->id_number)->toBe('K98765432');
});

test('without the documents permission the identity number is not even masked', function () {
    $this->permissions->allowed = false;

    [, $body] = newProfile($this);

    expect($body['rental_renter_profile'])->toMatchArray(['id_number_masked' => null, 'has_id_number' => true, 'documents_count' => null, 'can_view_documents' => false]);
});

test('a contact has one profile; a removed one comes back emptied', function () {
    [, $body] = newProfile($this);
    $id       = $body['rental_renter_profile']['id'];

    [$status, $body] = newProfile($this);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['This contact already has a renter profile.']);

    profileCall('DELETE', 'deleteRecord', 'renter-profiles/' . $id, [], ['id' => $id]);
    [$status, $body] = newProfile($this, ['licence_number' => 'NEW-1', 'id_number' => null, 'notes' => null]);

    expect($status)->toBe(200)
        ->and($body['rental_renter_profile'])->toMatchArray(['id' => $id, 'licence_number' => 'NEW-1', 'has_id_number' => false, 'notes' => null, 'date_of_birth' => '1990-02-01']);
});

test('the profile is validated', function () {
    [$status, $body] = newProfile($this, ['contact_uuid' => TestDatabase::contact(['company_uuid' => 'another-company']), 'licence_country' => 'SGP', 'date_of_birth' => '2999-01-01', 'id_document_type' => 'library_card']);

    expect($status)->toBe(400)
        ->and($body['errors'])->toBe([
            'That contact was not found in Fleet-Ops.',
            'Choose the country that issued the licence.',
            'The date of birth must be in the past.',
            'Choose passport, national ID, residence permit or other as the identity document.',
        ]);
});

test('an update keeps the identity number unless a new one is typed, and records who verified', function () {
    [, $body] = newProfile($this);
    $id       = $body['rental_renter_profile']['id'];

    [$status, $body] = profileCall('PUT', 'updateRecord', 'renter-profiles/' . $id, ['rental_renter_profile' => ['id_number' => '', 'verified' => true, 'contact_uuid' => TestDatabase::contact(), 'licence_expires_at' => '2020-01-01']], ['id' => $id]);
    $profile         = RentalRenterProfile::query()->first();

    expect($status)->toBe(200)
        ->and($body['rental_renter_profile'])->toMatchArray(['verified' => true, 'licence_expired' => true, 'contact_uuid' => $this->contact])
        ->and($profile->id_number)->toBe('K98765432')
        ->and($profile->verified_by_uuid)->toBe('user-rentals-test');

    $verifiedAt = $profile->verified_at->toIso8601String();
    profileCall('PUT', 'updateRecord', 'renter-profiles/' . $id, ['rental_renter_profile' => ['verified' => true, 'id_number' => 'X1']], ['id' => $id]);
    expect($profile->fresh()->verified_at->toIso8601String())->toBe($verifiedAt)
        ->and($profile->fresh()->id_number)->toBe('X1');

    [, $body] = profileCall('PUT', 'updateRecord', 'renter-profiles/' . $id, ['rental_renter_profile' => ['verified' => false]], ['id' => $id]);
    expect($body['rental_renter_profile']['verified'])->toBeFalse()
        ->and($profile->fresh()->verified_by_uuid)->toBeNull();

    [$status, $body] = profileCall('PUT', 'updateRecord', 'renter-profiles/' . $id, ['rental_renter_profile' => ['licence_country' => 'X']], ['id' => $id]);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['Choose the country that issued the licence.']);
});

test('scans are uploaded privately, listed, linked for a few minutes, logged and removed', function () {
    [, $body] = newProfile($this);
    $id       = $body['rental_renter_profile']['id'];

    [$status, $body] = profileCall('POST', 'uploadDocuments', 'renter-profiles/' . $id . '/documents', ['label' => 'licence_front'], ['id' => $id], ['file' => scan()]);
    $document        = $body['document'];
    $file            = File::query()->first();

    expect($status)->toBe(200)
        ->and($document)->toMatchArray(['name' => 'licence.png', 'label' => 'licence_front', 'content_type' => 'image/png', 'size' => strlen(base64_decode(SCAN_PNG))])
        ->and($file->only(['subject_uuid', 'subject_type', 'type', 'disk', 'company_uuid']))->toBe(['subject_uuid' => $id, 'subject_type' => RentalRenterProfile::class, 'type' => 'rental-renter-document', 'disk' => 'documents', 'company_uuid' => TestDatabase::COMPANY])
        ->and($file->path)->toStartWith('rentals/renter-documents/' . TestDatabase::COMPANY . '/')
        ->and($file->path)->not->toContain('licence')
        ->and(is_file($this->disk . '/' . $file->path))->toBeTrue();

    [, $body] = profileCall('GET', 'documents', 'renter-profiles/' . $id . '/documents', [], ['id' => $id]);
    expect($body['documents'])->toHaveCount(1)
        ->and($body['documents'][0]['uuid'])->toBe($document['uuid']);

    [$status, $body] = profileCall('GET', 'viewDocuments', 'renter-profiles/' . $id . '/documents/' . $document['uuid'], [], ['id' => $id, 'file' => $document['uuid']]);
    expect($status)->toBe(200)
        ->and($body['url'])->toStartWith('https://api.example.test/rentals/int/v1/renter-documents/' . $document['uuid'] . '?expires=')
        ->and($body['url'])->toContain('&signature=')
        ->and($body['expires_in'])->toBe(300)
        ->and(Capsule::table('activity')->get()->map(fn ($row) => [$row->log_name, $row->event, $row->subject_id, $row->causer_id, $row->company_id])->all())
        ->toBe([['rentals', 'document_viewed', $id, 'user-rentals-test', TestDatabase::COMPANY]]);

    $download = (new RenterProfileController())->downloadDocument(request(), $document['uuid']);
    expect($download->headers->get('Cache-Control'))->toContain('no-store')
        ->and($download->headers->get('Content-Disposition'))->toContain('licence.png');

    [$status] = profileCall('DELETE', 'deleteDocuments', 'renter-profiles/' . $id . '/documents/' . $document['uuid'], [], ['id' => $id, 'file' => $document['uuid']]);
    expect($status)->toBe(200)
        ->and(File::query()->count())->toBe(0)
        ->and(is_file($this->disk . '/' . $file->path))->toBeFalse();
});

test('an unknown document or a wrong upload is refused', function () {
    [, $body] = newProfile($this);
    $id       = $body['rental_renter_profile']['id'];

    foreach (['viewDocuments' => 'GET', 'deleteDocuments' => 'DELETE'] as $action => $method) {
        [$status, $body] = profileCall($method, $action, 'renter-profiles/' . $id . '/documents/nothing', [], ['id' => $id, 'file' => 'nothing']);
        expect($status)->toBe(404)->and($body['errors'])->toBe(['Document not found.']);
    }

    [$status, $body] = profileCall('POST', 'uploadDocuments', 'renter-profiles/' . $id . '/documents', ['label' => 'selfie'], ['id' => $id], ['file' => scan('notes.exe', 'MZ program', 'application/octet-stream')]);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['Upload a photo (JPG, PNG, WebP or HEIC) or a PDF.', 'Label the scan as the licence front, licence back, identity document or other.']);

    [$status, $body] = profileCall('POST', 'uploadDocuments', 'renter-profiles/' . $id . '/documents', [], ['id' => $id]);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['Choose a file to upload.']);

    $missing = (new RenterProfileController())->downloadDocument(request(), 'nothing');
    expect($missing->getStatusCode())->toBe(404);
});

test('documents need their own permission, on every route', function () {
    [, $body]                   = newProfile($this);
    $id                         = $body['rental_renter_profile']['id'];
    $this->permissions->allowed = false;

    foreach (['documents' => 'GET', 'uploadDocuments' => 'POST', 'viewDocuments' => 'GET', 'deleteDocuments' => 'DELETE'] as $action => $method) {
        $parameters      = $action === 'viewDocuments' || $action === 'deleteDocuments' ? ['id' => $id, 'file' => 'x'] : ['id' => $id];
        [$status, $body] = profileCall($method, $action, 'renter-profiles/' . $id . '/documents', [], $parameters, ['file' => scan()]);
        expect($status)->toBe(403)->and($body['errors'])->toBe(['You do not have permission to view licence and identity documents.']);
    }

    expect(File::query()->count())->toBe(0);
});

test('a company that keeps numbers only cannot upload scans', function () {
    RentalSettings::save(['store_document_files' => false]);
    [, $body] = newProfile($this);
    $id       = $body['rental_renter_profile']['id'];

    [$status, $body] = profileCall('POST', 'uploadDocuments', 'renter-profiles/' . $id . '/documents', [], ['id' => $id], ['file' => scan()]);

    expect($status)->toBe(400)->and($body['errors'][0])->toStartWith('Your company keeps licence and identity numbers only');
});

test('removing a profile removes its scans and its identity number', function () {
    [, $body] = newProfile($this);
    $id       = $body['rental_renter_profile']['id'];
    profileCall('POST', 'uploadDocuments', 'renter-profiles/' . $id . '/documents', [], ['id' => $id], ['file' => scan()]);
    $path = File::query()->value('path');

    [$status] = profileCall('DELETE', 'deleteRecord', 'renter-profiles/' . $id, [], ['id' => $id]);

    expect($status)->toBe(200)
        ->and(File::query()->count())->toBe(0)
        ->and(is_file($this->disk . '/' . $path))->toBeFalse()
        ->and(RentalRenterProfile::withTrashed()->first()->id_number)->toBeNull()
        ->and(RentalRenterProfile::query()->count())->toBe(0);
});

test('a profile of another company is not found, and nothing is removed in bulk', function () {
    $profile = RentalRenterProfile::create(['company_uuid' => 'another-company', 'contact_uuid' => $this->contact]);

    foreach (['updateRecord' => 'PUT', 'deleteRecord' => 'DELETE', 'documents' => 'GET'] as $action => $method) {
        [$status, $body] = profileCall($method, $action, 'renter-profiles/' . $profile->uuid, ['rental_renter_profile' => []], ['id' => $profile->uuid]);
        expect($status)->toBe(404)->and($body['errors'])->toBe(['Renter not found.']);
    }

    [$status, $body] = profileCall('DELETE', 'bulkDelete', 'renter-profiles/bulk-delete', ['ids' => [$profile->uuid]]);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['Renters cannot be removed in bulk.']);
});

test('on cloud storage a link is the storage\'s own signed URL', function () {
    Container::getInstance()->make('config')->set('filesystems.disks.cloud', ['driver' => 's3']);
    Container::getInstance()->instance('filesystem', new class {
        public function disk(string $name): object
        {
            return new class($name) {
                public function __construct(public string $name)
                {
                }

                public function temporaryUrl(string $path, DateTimeInterface $expires): string
                {
                    return sprintf('https://%s.example.test/%s?expires=%d', $this->name, $path, $expires->getTimestamp());
                }
            };
        }
    });
    Illuminate\Support\Facades\Storage::clearResolvedInstances();

    $link = (new RenterDocuments())->link(new File(['disk' => 'cloud', 'path' => 'rentals/x.png']));

    expect($link)->toBe('https://cloud.example.test/rentals/x.png?expires=' . now()->addMinutes(5)->getTimestamp());
});

test('documents go to the configured disk, else the default one', function () {
    expect((new RenterDocuments())->disk())->toBe('documents');

    Container::getInstance()->make('config')->set('rentals.documents.disk', 'private');
    expect((new RenterDocuments())->disk())->toBe('private');
});

test('the real permission check refuses without a signed-in user once the schema is seeded', function () {
    expect((new Permissions())->allows('rentals view-documents rental-renter-profile'))->toBeTrue();

    Capsule::table('permissions')->insert(['id' => 'p-docs', 'name' => 'rentals view-documents rental-renter-profile', 'guard_name' => 'sanctum']);
    expect((new Permissions())->allows('rentals view-documents rental-renter-profile'))->toBeFalse();
});
