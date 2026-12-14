<?php

namespace Fleetbase\Rentals\Http\Filter;

use Fleetbase\Http\Filter\Filter;

class RentalRenterProfileFilter extends Filter
{
    public function queryForInternal(): void
    {
        $this->builder->where('company_uuid', $this->session->get('company'))->with(['contact'])->withCount('documents');
    }

    /** Search by the contact's name, email or phone, or by licence number. Never by identity number. */
    public function query(?string $searchQuery): void
    {
        $like = '%' . $searchQuery . '%';
        $this->builder->where(function ($query) use ($like) {
            $query->where('licence_number', 'like', $like)
                ->orWhere('public_id', 'like', $like)
                ->orWhereHas('contact', fn ($contact) => $contact->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('phone', 'like', $like));
        });
    }

    public function contact(?string $contact): void
    {
        $this->builder->where('contact_uuid', $contact);
    }

    public function verified($verified): void
    {
        filter_var($verified, FILTER_VALIDATE_BOOLEAN) ? $this->builder->whereNotNull('verified_at') : $this->builder->whereNull('verified_at');
    }
}
