<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Vehicle Rentals API Routes
|--------------------------------------------------------------------------
|
| Console routes only: everything sits under rentals/int/v1 behind the
| 'fleetbase.protected' middleware, which requires a Fleetbase session.
| Version 1 has no public API-key routes.
|
*/
Route::prefix(config('rentals.api.routing.prefix', 'rentals'))->namespace('Fleetbase\Rentals\Http\Controllers')->group(
    function ($router) {
        $router->prefix(config('rentals.api.routing.internal_prefix', 'int'))->namespace('Internal')->group(
            function ($router) {
                $router->prefix(config('rentals.api.routing.version_prefix', 'v1'))->namespace('v1')->group(
                    function ($router) {
                        // A licence or identity scan, for a link the console was handed. The link's
                        // signature, valid for a few minutes, stands in for the session.
                        $router->group(['middleware' => ['signed']], function ($router) {
                            $router->get('renter-documents/{file}', 'RenterProfileController@downloadDocument')->name('rentals.renter-documents.download');
                            $router->get('rental-files/{file}', 'RentalController@downloadFile')->name('rentals.rental-files.download');
                        });

                        $router->group(
                            ['middleware' => ['fleetbase.protected']],
                            function ($router) {
                                $router->get('capabilities', 'CapabilityController@index');
                                $router->fleetbaseRoutes('rate-plans');
                                $router->fleetbaseRoutes('rental-vehicles', function ($router, $controller) {
                                    $router->get('available', $controller('available'));
                                });
                                $router->fleetbaseRoutes('rentals', function ($router, $controller) {
                                    $router->post('price', $controller('price'));
                                    $router->get('today', $controller('today'));
                                    $router->post('{id}/confirm', $controller('confirm'));
                                    $router->post('{id}/cancel', $controller('cancel'));
                                    $router->post('{id}/no-show', $controller('noShow'));
                                    $router->post('{id}/check-out', $controller('checkOut'));
                                    $router->post('{id}/check-in', $controller('checkIn'));
                                    $router->post('{id}/check-in/preview', $controller('checkInPreview'));
                                    $router->get('{id}/handovers', $controller('handovers'));
                                    $router->post('{id}/photos', $controller('uploadPhoto'));
                                    $router->delete('{id}/photos/{file}', $controller('deletePhoto'));
                                    $router->post('{id}/extend', $controller('extend'));
                                    $router->post('{id}/invoice', $controller('invoice'));
                                    $router->post('{id}/close', $controller('close'));
                                    $router->get('{id}/statement', $controller('statement'));
                                    $router->post('{id}/deposit/receive', $controller('receiveDeposit'));
                                    $router->post('{id}/deposit/refund', $controller('refundDeposit'));
                                    $router->post('{id}/charges', $controller('addCharge'));
                                    $router->put('{id}/charges/{charge}', $controller('updateCharge'));
                                    $router->delete('{id}/charges/{charge}', $controller('deleteCharge'));
                                    $router->post('{id}/charges/{charge}/waive', $controller('waiveCharge'));
                                });
                                $router->fleetbaseRoutes('renter-profiles', function ($router, $controller) {
                                    $router->get('{id}/documents', $controller('documents'));
                                    $router->post('{id}/documents', $controller('uploadDocuments'));
                                    $router->get('{id}/documents/{file}', $controller('viewDocuments'));
                                    $router->delete('{id}/documents/{file}', $controller('deleteDocuments'));
                                });
                                $router->fleetbaseRoutes('rental-bookings', function ($router, $controller) {
                                    $router->post('block', $controller('block'));
                                });
                                $router->get('analytics/metrics', 'AnalyticsController@metrics');
                                $router->get('analytics/reports/{report}', 'AnalyticsController@report');
                                $router->get('analytics/vehicles/{vehicle}', 'AnalyticsController@vehicle');
                                $router->get('settings', 'SettingController@show');
                                $router->put('settings', 'SettingController@update');
                            }
                        );
                    }
                );
            }
        );
    }
);
