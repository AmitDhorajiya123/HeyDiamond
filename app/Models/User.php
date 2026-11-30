<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Passport\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'mobile_no',
        'role',
        'markup',
        'status',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'deleted_at' => 'datetime',
            'markup' => 'float',
        ];
    }

    /**
     * Price-range markup slabs configured for this customer.
     */
    public function markups()
    {
        return $this->hasMany(CustomerMarkup::class)->orderBy('min_value');
    }

    /**
     * CSV imports uploaded by this user.
     */
    public function imports()
    {
        return $this->hasMany(ImportLog::class, 'user_id');
    }

    /**
     * Diamonds imported by this user (morph source).
     */
    public function diamonds()
    {
        return $this->morphMany(Diamond::class, 'source');
    }

    public function diamondReservationLogs()
    {
        return $this->hasMany(DiamondReservationLog::class);
    }
}
