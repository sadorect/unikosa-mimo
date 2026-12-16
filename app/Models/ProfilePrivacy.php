<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProfilePrivacy extends Model
{
    use HasFactory;

    protected $table = 'profile_privacy';

    protected $fillable = [
        'user_id', 'show_email', 'show_phone', 'show_dob',
        'show_profession', 'show_skills', 'show_social_links', 'show_location', 'show_on_leaderboard',
        'notify_email_messages', 'notify_business_inapp', 'notify_business_email', 'notify_set_messages',
        'email_tips', 'email_digest', 'email_invite_asks', 'email_birthday',
    ];

    /** Mirrors the column defaults, for members who have no row yet. */
    protected $attributes = [
        'show_email' => false,
        'show_phone' => false,
        'show_dob' => false,
        'show_profession' => true,
        'show_skills' => true,
        'show_social_links' => true,
        'show_location' => true,
        'show_on_leaderboard' => false,
        'notify_email_messages' => true,
        'notify_business_inapp' => true,
        'notify_business_email' => false,
        'notify_set_messages' => true,
        'email_tips' => true,
        'email_digest' => true,
        'email_invite_asks' => true,
        'email_birthday' => true,
    ];

    protected $casts = [
        'show_email' => 'boolean',
        'show_phone' => 'boolean',
        'show_dob' => 'boolean',
        'show_profession' => 'boolean',
        'show_skills' => 'boolean',
        'show_social_links' => 'boolean',
        'show_location' => 'boolean',
        'show_on_leaderboard' => 'boolean',
        'notify_email_messages' => 'boolean',
        'notify_business_inapp' => 'boolean',
        'notify_business_email' => 'boolean',
        'notify_set_messages' => 'boolean',
        'email_tips' => 'boolean',
        'email_digest' => 'boolean',
        'email_invite_asks' => 'boolean',
        'email_birthday' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
