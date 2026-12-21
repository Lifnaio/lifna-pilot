<?php

namespace App\Services\Legal;

class CompanyDetails
{
    /**
     * The operator's registered details for the public pages' footer. A UK company must show its registered name,
     * number and office on its website; a self-hosted install that sets none shows nothing.
     */
    public static function line(): ?string
    {
        $name = config('pilot.privacy.legal_name');

        if (! $name) {
            return null;
        }

        return collect([
            $name,
            ($number = config('pilot.privacy.company_number')) ? 'Company number '.$number : null,
            ($office = config('pilot.privacy.registered_office')) ? 'Registered office: '.$office : null,
        ])->filter()->implode(' · ');
    }
}
