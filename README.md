# Mage

[![Tests](https://github.com/Genaker/mage2/actions/workflows/tests.yml/badge.svg)](https://github.com/Genaker/mage2/actions/workflows/tests.yml)

Magento 2 with one class to remember. No constructors with ten parameters, no factories, no search criteria:

```php
$product = Mage::product('24-MB01');

$orders = Mage::orders()->where('status', 'pending')->where('grand_total', '>', 100)->latest()->limit(10)->get();

Mage::cart()->add('MH01', 1, ['color' => 'Black', 'size' => 'M']);
```

It reads like Laravel, and what you get are the usual objects of Magento: `$product` is `Magento\Catalog\Model\Product`,
with its events, plugins and prices.

## Install

```bash
composer require mage/mage
bin/magento module:enable Mage_Mage
bin/magento setup:upgrade
```

PHP 8.1 or newer, MySQL, MariaDB or PostgreSQL. In a class with a namespace write `\Mage::` or `use Mage;`.

## Products

```php
use Mage\Product\Product;

Mage::product('24-MB01');           // by SKU (text), null when there is none
Mage::product(12);                  // by ID (number)
Product::findOrFail('24-MB01');     // an exception when there is none

Product::create(['sku' => 'cup', 'name' => 'Cup', 'price' => 5, 'qty' => 10]);
Product::update('cup', ['price' => 6]);     // only this attribute, without saving the whole product
Product::setStock('cup', 25);
Product::stock('cup');                      // 25.0
Product::delete('cup');
```

## Queries

`Mage::products()`, `Mage::categories()`, `Mage::orders()` and `Mage::customers()` start a query.
Any other collection: `Mage::query(\Magento\Cms\Model\ResourceModel\Page\Collection::class)`.

```php
Mage::products()
    ->where('type_id', 'simple')
    ->where('price', '<', 50)
    ->whereIn('color', [49, 50])
    ->orderBy('name')
    ->limit(20)
    ->get();                                        // a collection of Laravel: ->map(), ->filter(), ->groupBy() ...

Mage::orders()->where('customer_id', 5)->sum('grand_total');
Mage::orders()->whereBetween('created_at', ['2026-01-01', '2026-02-01'])->count();
Mage::products()->pluck('name', 'sku');             // ['24-MB01' => 'Joust Duffle Bag', ...]
Mage::customers()->where('email', 'anna@example.com')->exists();

foreach (Mage::orders()->lazy() as $order) {        // a million orders, only a part of them in the memory
}
```

| | |
|---|---|
| Conditions | `where` `whereNot` `whereIn` `whereNotIn` `whereNull` `whereNotNull` `whereBetween` `whereLike` `when` |
| Order and parts | `select` `orderBy` `orderByDesc` `latest` `oldest` `limit` `offset` `forPage` |
| Results | `get` `first` `firstOrFail` `find` `pluck` `ids` `count` `exists` `sum` `avg` `min` `max` |
| Big lists | `lazy` `chunk` `each` |

Other methods go to Magento's collection: `Mage::products()->addCategoriesFilter(['eq' => 3])->get()`.
Products that are switched off or not in stock are in the list too, add a condition when you do not want them.

## Cart and order

```php
use Mage\Cart\Cart;

$order = Cart::create()                             // or Mage::cart(), the cart of the visitor
    ->add('24-MB01', 2)
    ->add('MH01', 1, ['color' => 'Black', 'size' => 'M'])
    ->email('anna@example.com')                     // or ->customer(5)
    ->address([
        'firstname' => 'Anna', 'lastname' => 'Bond', 'street' => '1 Main street', 'city' => 'Austin',
        'region' => 'TX', 'postcode' => '78701', 'country_id' => 'US', 'telephone' => '5125550100',
    ])
    ->shipping('flatrate_flatrate')
    ->payment('checkmo')
    ->order();

$order->getIncrementId();
```

Mistakes are explained: `The product MH01 has no color "Pink". Possible: Black, Gray, Orange`.

Also: `update('24-MB01', 3)`, `remove('24-MB01')`, `clear()`, `coupon('SALE')`, `items()`, `has()`, `count()`, `subtotal()`,
`total()`, `shippingMethods()`, `quote()` for Magento's own object.

## Customers and orders

```php
use Mage\Customer\Customer;

Customer::create(['firstname' => 'Anna', 'lastname' => 'Bond', 'email' => 'anna@example.com'], 'Strong-pass-1');
Mage::customer('anna@example.com');                 // by e-mail or ID
Mage::order('000000012');                           // by number (text) or ID (number)
```

## Database

[Laravel's query builder](https://laravel.com/docs/queries) on any table, and Eloquent when you want it:

```php
Mage::table('sales_order')->where('grand_total', '>', 100)->count();
Mage::table('sales_order', 'o')->join('sales_order_item as i', 'i.order_id', '=', 'o.entity_id')->get();

Mage::transaction(function () {                     // everything is saved, or nothing
    Mage::product('cup')->setPrice(7)->save();
    Mage::table('my_log')->insert(['text' => 'new price']);
});

class Subscriber extends \Mage\DB\Model
{
    protected $table = 'newsletter_subscriber';
    protected $primaryKey = 'subscriber_id';
    public $timestamps = false;
}
Subscriber::where('subscriber_status', 1)->count();
```

There is no second connection: Laravel and Magento share one, so they also share their transactions.
`Mage::getConnection()` is Magento's own adapter.

## Settings, cache, log and the rest

```php
Mage::config('general/locale/code');
Mage::config('my/module/limit', 10);                // 10 when it is not set
Mage::setConfig('my/module/limit', 20);

$rates = Mage::cache()->remember('rates', 3600, fn () => loadRates());
Mage::cache()->put('key', ['a' => 1], 60, ['my_tag']);
Mage::cache()->flush('my_tag');

Mage::log('text');                                  // var/log/mage-log.log
Mage::log($product, 'import.log');                  // any value, any file in var/log
Mage::error('Payment failed', ['order' => 5]);

Mage::request('id');
Mage::url('customer/account');
Mage::store()->getCode();
Mage::event('my_event', ['order' => $order]);

Mage::get(\Magento\Catalog\Helper\Image::class);    // any class of Magento
Mage::make(\My\Import::class, ['file' => 'a.csv']); // a new object

Mage::dd($anything);                                // show and stop
Mage::log(Mage::trace());                           // where the code came from
```

## Scripts and the terminal

A script anywhere in the shop:

```php
<?php
require __DIR__ . '/vendor/autoload.php';
Mage::boot();                                       // or Mage::boot('adminhtml')

echo Mage::products()->count();
```

PHP with the shop inside, after `composer require --dev psy/psysh`:

```bash
bin/magento tinker
bin/magento tinker --execute 'Mage::orders()->sum("grand_total")'
```

## Upgrade from 2.x

**If you use 2.x, upgrade.** It had a public page `/report` that showed the data of the request, and files from
`var/report`, to anybody. The page is gone.

The names of 2.x still work: `Mage::get()`, `Mage::getConfigValue()`, `Mage::log()`, `DB2::table()`, `Product::getBySku()`,
`Cart::addProducts()` and others. What is different:

- `Mage::cart()` gives `Mage\Cart\Cart`; Magento's object is `Mage::cart()->quote()`.
- `Cart::submit()` is gone: it made an order for an invented customer. Use `order()`.
- `Cache::set()` really uses its tags and its time. Values are saved as JSON, objects are refused.
- Kint and PsySH are not installed any more, `dd()` and `dump()` use Symfony's VarDumper.
- Composer copies no files into your shop.

## Tests

They run in a shop with Magento's sample data and take their changes back:

```bash
vendor/bin/phpunit -c vendor/mage/mage/phpunit.xml.dist
```

GitHub runs them with MySQL and with PostgreSQL, before and after `setup:di:compile`.
The package of Composer has no tests inside, take them from the repository.

## License

GPL-3.0
