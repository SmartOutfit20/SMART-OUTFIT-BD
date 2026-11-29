<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_ADMIN = 'admin';

    public const ROLE_STAFF = 'staff';

    public const ROLES = [self::ROLE_ADMIN, self::ROLE_STAFF];

    /** Roles that may sign in to the admin panel. */
    public const STAFF_ROLES = ['admin', 'manager', 'support', 'inventory', 'staff'];

    public const PERMISSIONS = [
        'products' => [
            'label' => 'Products & Inventory',
            'items' => [
                'products.view'   => 'View Products & Inventory',
                'products.create' => 'Add & Edit Products',
                'products.delete' => 'Delete Products',
            ],
        ],
        'orders' => [
            'label' => 'Orders & Sales',
            'items' => [
                'orders.view'   => 'View Orders & Invoices',
                'orders.manage' => 'Update Status & Send to Courier',
                'orders.delete' => 'Delete & Reject Orders',
            ],
        ],
        'crm' => [
            'label' => 'CRM & Reviews',
            'items' => [
                'customers.manage' => 'Customer CRM & Abandoned Carts',
                'reviews.manage'   => 'Approve & Delete Reviews',
            ],
        ],
        'marketing' => [
            'label' => 'Marketing & Catalog',
            'items' => [
                'catalog.manage'   => 'Categories, Banners & Features',
                'marketing.manage' => 'Coupons, Flash Sale & Landing Pages',
                'messages.manage'  => 'Contact Messages',
            ],
        ],
        'system' => [
            'label' => 'System & Management',
            'items' => [
                'media.manage'       => 'Media Manager',
                'fraud_guard.manage' => 'Fraud Guard & Blocked IPs',
                'admins.manage'      => 'Manage Staff & Roles',
                'settings.manage'    => 'Store Settings & Payments',
            ],
        ],
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'permissions',
        'phone',
        'address',
        'city',
        'postal_code',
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

    public function isSuperAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    /** Any staff member with access to the admin panel. */
    public function isAdmin(): bool
    {
        return in_array($this->role, self::STAFF_ROLES, true);
    }

    public function isCustomer(): bool
    {
        return ! $this->isAdmin();
    }

    public function hasPermission(string $permission): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $perms = $this->permissions ?? [];

        return is_array($perms) && in_array($permission, $perms, true);
    }

    public function hasVerifiedEmail(): bool
    {
        return $this->email_verified_at !== null;
    }

    /** Public URL of the profile photo, or null when none was uploaded. */
    public function avatarUrl(): ?string
    {
        return $this->avatar ? Storage::disk('avatars')->url($this->avatar) : null;
    }

    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function vendor(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Vendor::class);
    }

    public function isVendor(): bool
    {
        return $this->vendor !== null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password'          => 'hashed',
            'permissions'       => 'array',
        ];
    }
}
