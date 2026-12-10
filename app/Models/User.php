<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens;

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'active' => 'boolean'];
    }

    public function isStaff(): bool
    {
        return in_array($this->role, ['admin', 'employee'], true);
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function services()
    {
        return $this->belongsToMany(Service::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    /** Forme envoyée au front (connexion, /auth/me). */
    public function toSession(): array
    {
        $data = ['id' => $this->id, 'name' => $this->name, 'email' => (string) $this->email, 'role' => $this->role, 'phone' => (string) $this->phone];
        if ($this->role === 'client') {
            $data['client_id'] = $this->client_id;
        }

        return $data;
    }
}
