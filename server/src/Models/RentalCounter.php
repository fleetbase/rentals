<?php

namespace Fleetbase\Rentals\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The next rental number of a company. Read and advanced only under a row lock,
 * by {@see \Fleetbase\Rentals\Services\RentalNumbers}.
 */
class RentalCounter extends Model
{
    protected $table = 'rental_counters';

    protected $fillable = ['company_uuid', 'next_number'];

    protected $casts = ['next_number' => 'integer'];
}
