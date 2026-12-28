<?php

namespace App\Models;

use Database\Factories\CrmFieldFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One of the account's contact fields: what a contact's `fields` hold under its key. Most are made from a join
 * form's or booking page's questions when someone answers them (App\Services\Crm\CrmFields), and the owner can add,
 * rename and delete them.
 *
 *   type  text | textarea | email | phone | number | url | date | choice (options) | yes_no
 */
class CrmField extends Model
{
    /** @use HasFactory<CrmFieldFactory> */
    use HasFactory;

    public const TYPES = [
        'text' => 'Short text',
        'textarea' => 'Paragraph',
        'email' => 'E-mail',
        'phone' => 'Phone number',
        'number' => 'Number',
        'url' => 'Website',
        'date' => 'Date',
        'choice' => 'Choice',
        'yes_no' => 'Yes or no',
    ];

    /** One account keeps at most this many fields. */
    public const MAX_PER_ACCOUNT = 100;

    protected $fillable = ['user_id', 'key', 'label', 'type', 'options', 'position'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'options' => 'array',
            'position' => 'integer',
        ];
    }
}
