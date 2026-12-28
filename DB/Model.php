<?php
declare(strict_types=1);

namespace Mage\DB;

/**
 * Eloquent model for a table of Magento.
 *
 * class Subscriber extends \Mage\DB\Model
 * {
 *     protected $table = 'newsletter_subscriber';
 *     protected $primaryKey = 'subscriber_id';
 * }
 */
abstract class Model extends \Illuminate\Database\Eloquent\Model
{
    /** Few tables of Magento have created_at and updated_at that Laravel can fill in */
    public $timestamps = false;
    protected $guarded = [];

    public static function resolveConnection($connection = null)
    {
        DB2::boot();

        return parent::resolveConnection($connection);
    }
}
