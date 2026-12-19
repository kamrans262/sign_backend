<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Client extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'company_id', 'full_name', 'company_name', 'address',
        'country_iso_code', 'dialing_code', 'phone_number',
        'email', 'notes', 'source', 'request_key', 'request_fingerprint',
        'vat_basis_points', 'logo_data',
    ];

    protected $hidden = ['logo_data'];

    protected $casts = ['vat_basis_points' => 'integer'];

    public function serviceQuotes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ServiceQuote::class);
    }

    public function serviceJobs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ServiceJob::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
