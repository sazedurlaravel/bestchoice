<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;

class CourierSetting extends Model
{
    protected $fillable = [
        'courier', 'enabled', 'api_key', 'secret_key', 'merchant_id', 'auxiliary_secret', 'meta', 'token_cache', 'config_revision',
        'last_connection_status', 'last_connection_message', 'last_connection_tested_at',
    ];

    protected $hidden = ['api_key', 'secret_key', 'merchant_id', 'auxiliary_secret', 'token_cache'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'api_key' => 'encrypted',
            'secret_key' => 'encrypted',
            'merchant_id' => 'encrypted',
            'auxiliary_secret' => 'encrypted',
            'meta' => 'array',
            'token_cache' => 'encrypted:array',
            'last_connection_tested_at' => 'datetime',
        ];
    }

    /**
     * Whether the saved credentials are complete enough to call the provider's API.
     * Paperfly additionally requires a merchant/user id alongside the api key and password.
     * Pathao additionally requires a username + password (auxiliary_secret) and a store id.
     */
    public function configured(): bool
    {
        try {
            if ($this->courier === 'paperfly') {
                return filled($this->api_key) && filled($this->secret_key) && filled($this->merchant_id);
            }

            if ($this->courier === 'pathao') {
                return filled($this->api_key) && filled($this->secret_key) && filled($this->merchant_id)
                    && filled($this->auxiliary_secret) && filled($this->meta['store_id'] ?? null);
            }

            if ($this->courier === 'carrybee') {
                return filled($this->api_key) && filled($this->secret_key) && filled($this->merchant_id)
                    && filled($this->meta['store_id'] ?? null);
            }

            return filled($this->api_key) && filled($this->secret_key);
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * A display-safe partial preview of an encrypted credential field (e.g. "••••••ab12"),
     * so the admin can recognise a saved value without the full secret ever reaching the browser.
     * Returns null when the field is empty.
     */
    public function maskedPreview(string $field): ?string
    {
        try {
            $value = $this->{$field};
        } catch (DecryptException) {
            return null;
        }

        if (! filled($value)) {
            return null;
        }

        $value = (string) $value;
        $length = mb_strlen($value);
        $visible = min(4, $length);
        $maskLength = min(max($length - $visible, 4), 10);

        return str_repeat('•', $maskLength).mb_substr($value, -$visible);
    }
}
