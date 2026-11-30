<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceQuoteItem extends Model
{
    public $timestamps = false;
    protected $fillable = [
        'service_quote_id','position','title','description','quantity','dimensions',
        'unit_price_minor','other_fields','unresolved_fields','photo_paths',
    ];
    protected function casts(): array
    {
        return ['other_fields'=>'array','unresolved_fields'=>'array','photo_paths'=>'array'];
    }
    /** Private storage only; callers must already have authorized the quote. */
    public function photoData(): array
    {
        return array_map(function (string $path): string {
            $bytes = \Illuminate\Support\Facades\Storage::disk('local')->get($path);
            if (!is_string($bytes) || $bytes === '') {
                throw new \RuntimeException('A quotation photo is missing.');
            }
            return base64_encode($bytes);
        }, $this->photo_paths ?? []);
    }

    public function quote(): BelongsTo { return $this->belongsTo(ServiceQuote::class, 'service_quote_id'); }
}
