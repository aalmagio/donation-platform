<?php

namespace App\Models;

use App\Enums\Frequency;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Campaign extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'amounts' => 'array',
            'allowed_origins' => 'array',
            'crm_codes' => 'array',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /** Importo minimo in centesimi, oppure null se la frequenza non è offerta. */
    public function minimumFor(Frequency $frequency): ?int
    {
        return $this->amounts[$frequency->value]['min'] ?? null;
    }

    /** Il donatore può tornare solo su siti dichiarati dalla campagna o su questo stesso sito. */
    public function allowsReturnTo(string $url): bool
    {
        $origin = self::originOf($url);

        return $origin !== null && in_array(
            $origin,
            array_map(self::originOf(...), [...($this->allowed_origins ?? []), config('app.url')]),
            true,
        );
    }

    private static function originOf(string $url): ?string
    {
        // Caratteri che i browser interpretano in modo diverso da parse_url().
        if (preg_match('/[\\\\\s[:cntrl:]]/', $url)) {
            return null;
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');

        if (! in_array($scheme, ['http', 'https'], true) || empty($parts['host']) || isset($parts['user'])) {
            return null;
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme.'://'.strtolower($parts['host']).':'.$port;
    }
}
