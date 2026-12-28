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

PHP 8.1 or newer. In a class with a namespace write `\Mage::` or `use Mage;`.

### MySQL and PostgreSQL

The same code works with MySQL, MariaDB and PostgreSQL, and there is nothing to set: the library uses the connection that
Magento has. Magento itself runs on PostgreSQL with [PostGento](https://github.com/Genaker/postgento). Only SQL that you
write yourself must fit your database: `IFNULL()` does not exist in PostgreSQL, `COALESCE()` works in both.
The tests run with MySQL 8.4 and PostgreSQL 18.

### Versions and conflicts in Composer

Laravel's database library can be from 10 to 13, and Composer takes the newest one that fits your shop. GitHub checks it on
every change, also together with [Laragento](https://github.com/Genaker/laragento):

| Magento | PHP | Laravel's database library that Composer takes | Packages of Magento that change |
|---|---|---|---|
| 2.4.4, 2.4.5, 2.4.6 | 8.1 | 10 | none |
| 2.4.7 | 8.2 | 12 | none |
| 2.4.8 | 8.3 | 12 | none |

There can be a conflict only when another module of your shop needs an old version, for example Laravel 9 or older. Then:

1. `composer why-not illuminate/database 12` names the package that is in the way.
2. Update the module that asks for the old version. Usually this is enough.
3. `composer require mage/mage -W --dry-run` shows what would change if Composer may also update installed packages.
   If you agree with the list, run it without `--dry-run`.
4. If your shop needs a version that is not in our range, open an issue.

Do not use `--ignore-platform-reqs`, an alias such as `"3.0 as 2.0"`, or a second `vendor` folder inside a module. PHP
loads a class only once, so both sides get the version that was loaded first: Composer is quiet, and the shop breaks later.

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

Pictures, prices, categories and other products on the page:

```php
Product::addImage('cup', '/tmp/cup.jpg');               // the main picture; with [] one more for the gallery
Product::images('cup');                                 // their addresses
Product::specialPrice('cup', 4.5, to: '2027-01-31');    // null takes it away
Product::tierPrices('cup', [10 => 4, 50 => 3.5]);       // cheaper from 10 and from 50 pieces
Product::setCategories('cup', [3, 5]);
Product::link('cup', ['plate', 'spoon'], 'upsell');     // or related, crosssell
```

A product with options, made from simple ones:

```php
use Mage\Attribute\Attribute;

Attribute::create('material', 'select', 'Material', ['Wood', 'Steel']);
Attribute::addOption('material', 'Glass');              // gives its ID, also when it is there already
Attribute::optionId('material', 'Wood');
Attribute::options('material');                         // [ID => name]

Product::createConfigurable(['sku' => 'cups', 'name' => 'Cups'], ['material'], ['cup-wood', 'cup-glass']);
Product::options('cups');                               // ['material' => ['Wood', 'Glass']]
Product::children('cups');
```

Reviews:

```php
use Mage\Review\Review;

Review::create('cup', ['nickname' => 'Anna', 'title' => 'Good', 'detail' => 'I like it', 'stars' => 5]);
Review::approve($id);
Review::of('cup')->latest()->get();
```

Sets, bundles and options that a customer fills in:

```php
Product::createGrouped(['sku' => 'set', 'name' => 'Set'], ['cup' => 2, 'plate' => 1]);
Product::createBundle(['sku' => 'kit', 'name' => 'Kit'], ['Ball' => ['ball-s', 'ball-m'], 'Strap' => ['strap' => 2]]);
Product::addOption('cup', 'Text on the cup', price: 5, maxLength: 20);
Product::addOption('cup', 'Paper', values: ['Simple' => 0, 'Gift' => 3], required: true);

Mage::cart()->add('kit', 1, ['Ball' => 'ball-m', 'Strap' => 'strap']);
Mage::cart()->add('cup', 1, ['Text on the cup' => 'Anna', 'Paper' => 'Gift']);
```

## Categories

```php
use Mage\Category\Category;

$cups = Category::create(['name' => 'Cups', 'parent_id' => 3]);
Category::update($id, ['name' => 'Big cups']);
Category::move($id, $newParentId);
Category::delete($id);
Category::tree();                                       // the whole menu: id, name, active, children

Category::addProducts($id, ['cup', 'plate']);
Category::removeProducts($id, 'cup');
Category::products($id)->forSale()->get();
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
| Conditions | `where` `whereNot` `whereIn` `whereNotIn` `whereNull` `whereNotNull` `whereBetween` `whereLike` `whereDate` `whereAny` `when` `unless` |
| Only for products | `forSale` `enabled` `inStock` `whereCategory` `search` `store` |
| Order and parts | `select` `orderBy` `orderByDesc` `latest` `oldest` `inRandomOrder` `limit` `offset` `forPage` |
| Results | `get` `first` `firstOrFail` `firstWhere` `sole` `find` `value` `pluck` `ids` `count` `countBy` `exists` `doesntExist` `sum` `avg` `min` `max` `paginate` |
| Big lists | `lazy` `chunk` `each` |
| Changes | `update` `delete` |
| To look inside | `toSql` `dump` `dd` |

```php
Mage::orders()->whereAny(['status' => 'pending'], ['grand_total', '>', 100])->get();    // OR
Mage::orders()->whereDate('created_at', '2026-12-28')->sum('grand_total');              // a day in the time zone of the shop
Mage::orders()->countBy('status');                                                      // ['pending' => 5, 'complete' => 12]
Mage::products()->forSale()->search('blue cup')->paginate(20);                          // ->items, ->total, ->last

Mage::products()->whereCategory(5)->update(['price' => 9]);     // gives how many
Mage::pages()->where('is_active', 0)->delete();
```

**`update()` and `delete()` change everything that is found**, like in Laravel. Without conditions it is the whole table.
There is no `orWhere()`, use `whereAny()`.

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
`discount()`, `tax()`, `shippingPrice()`, `total()`, `shippingMethods()`, `paymentMethods()`, `delete()`, `quote()` for Magento's
own object.

## After the order

```php
use Mage\Order\Order;

Order::invoice('000000012');                                    // everything, and takes the money
Order::ship('000000012', tracking: '1Z999', carrier: 'ups');
Order::refund('000000012');

Order::invoice('000000012', ['cup' => 1]);                      // only a part: SKU => quantity
Order::ship('000000012', ['cup' => 1]);
Order::refund('000000012', ['cup' => 1], shipping: 0, restock: true);

Order::cancel('000000012');
Order::hold('000000012');
Order::unhold('000000012');
Order::comment('000000012', 'Call before the delivery', visible: true);
```

`refund()` only writes the refund down. `online: true` gives the money back through the payment method.
The customer gets an e-mail only with `notify: true`.

The same products once more, in a new cart with the options, the customer and the addresses of the order:

```php
Order::reorder('000000012')->shipping('flatrate_flatrate')->payment('checkmo')->order();
```

Its documents, or the ones of all orders:

```php
Order::invoices('000000012')->get();
Order::shipments()->where('created_at', '>', '2026-12-01')->get();
Order::creditmemos()->count();
```

## Coupons

```php
use Mage\Coupon\Coupon;

Coupon::create('SALE10', percent: 10);
Coupon::create('MINUS5', amount: 5, minimum: 50, to: '2027-01-31', usesPerCustomer: 1);
Coupon::create('FREE', freeShipping: true);
Coupon::find('SALE10')?->getTimesUsed();
Coupon::delete('SALE10');
```

## Price rules

A sale in the catalog, before the product is in the cart:

```php
use Mage\PriceRule\PriceRule;

PriceRule::create('Bags -20%', percent: 20, categories: [4], to: '2027-01-31');
PriceRule::create('Two bags', price: 25, skus: ['24-MB01', '24-MB04'], groups: [2]);
PriceRule::disable('Bags -20%');
PriceRule::delete('Bags -20%');
PriceRule::apply();   // counts the prices now; without it Magento does it itself, by cron if the index is "by schedule"
```

## Reports

```php
use Mage\Report\Report;

Report::sales('2026-12-01', '2026-12-31');      // every day: orders, items, total, refunded, average
Report::sales('2026-01-01', by: 'month');
Report::bestsellers(limit: 20);
Report::customers();                            // who paid the most
Report::abandonedCarts(hours: 24);
Report::lowStock(5);                            // ['24-MB01' => 2.0, ...]
```

The last 30 days if there are no dates. The numbers come from the orders themselves, without "Refresh Statistics".

## Customers and orders

```php
use Mage\Customer\Customer;

Customer::create(['firstname' => 'Anna', 'lastname' => 'Bond', 'email' => 'anna@example.com'], 'Strong-pass-1');
Customer::update('anna@example.com', ['lastname' => 'Lee', 'group_id' => 2]);
Customer::setPassword('anna@example.com', 'New-pass-2');
Customer::addAddress('anna@example.com', ['street' => '1 Main street', 'city' => 'Austin', 'region' => 'TX',
    'postcode' => '78701', 'country_id' => 'US', 'telephone' => '5125550100']);
Customer::addresses('anna@example.com');
Customer::groups();                                 // [1 => 'General', ...]
Customer::delete('anna@example.com');

Customer::attempt($email, $password);               // logs in when the password is right
Customer::login('anna@example.com');                // without a password
Customer::logout();
Mage::customer();                                   // who is logged in, or null

Customer::subscribe('anna@example.com');            // newsletter; also unsubscribe() and isSubscribed()
\Mage\Wishlist\Wishlist::of('anna@example.com')->add('cup')->items();

Mage::customer('anna@example.com');                 // by e-mail or ID
Mage::order('000000012');                           // by number (text) or ID (number)
```

Groups of customers and people who work in the admin panel:

```php
use Mage\Admin\Admin;
use Mage\Customer\Group;

Group::create('VIP');
Group::add('VIP', 'anna@example.com');

Admin::create('anna', 'anna@example.com', 'Strong-pass-1', 'Anna', 'Bond', role: 'Administrators');
Admin::setPassword('anna', 'Strong-pass-2');
Admin::disable('anna');
Admin::roles();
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

```

### Eloquent models

`Mage::model()` gives a ready model for a table of Magento: 350 of them, from
[Laragento](https://github.com/Genaker/laragento), which Composer installs too. The most used ones have
[short names](https://github.com/Genaker/laragento#short-names), such as `product`, `category`, `customer`, `cart`, `order`, `invoice`.

```php
Mage::model('order')->with('items')->where('status', 'pending')->latest()->limit(10)->get();
Mage::model('customer')->has('orders')->pluck('email');
Mage::model('newsletter_subscriber')->where('subscriber_status', 1)->count();     // any table of Magento

Mage::model('product')->forStore(1)->selectAttributes(['name', 'price'])->selectLabels(['color'])
    ->whereAttribute('price', '>', 50)->get();
```

| | `Mage::orders()`, `Mage::products()` | `Mage::model('order')` |
|---|---|---|
| You get | objects of Magento | Eloquent models |
| Events, plugins, prices | yes | no |
| Relations | methods of Magento | `with()`, `has()`, `whereHas()` |
| Good for | changing products and orders, selling | reading: reports, export, ERP, API |

**Write with care.** `Mage::model('...')->update()` changes only the table. Magento does not run its events and does not
refresh its indexes and cache. To change products and orders use `Mage::product()` and `Mage::order()`.

For a table of another module write your own model:

```php
class Message extends \Mage\DB\Model
{
    protected $table = 'my_message';
    protected $primaryKey = 'message_id';
}
Message::where('is_read', 0)->count();
```

There is no second connection: Laravel and Magento share one, so they also share their transactions.
`Mage::getConnection()` is Magento's own adapter. When the connection is lost or Magento opens it again, Laravel follows.

## Pages and blocks

```php
use Mage\Cms\{Block, Page};

Page::create(['identifier' => 'about-us', 'title' => 'About us', 'content' => '<p>Hello</p>']);
Page::update('about-us', ['title' => 'Who we are']);
Block::html('footer_links');                        // as visitors see it, with widgets and variables
Mage::page('about-us');
Mage::blocks()->where('is_active', 1)->get();
```

## E-mail, files, HTTP

```php
Mage::mail('anna@example.com')->subject('Hello')->html('<b>Hello</b>')->attach('/tmp/price.pdf')->send();
Mage::mail('anna@example.com')->template('my_template', ['name' => 'Anna'])->send();

Mage::files('media')->put('my/a.txt', 'text');      // also get, append, exists, delete, copy, move, list, path, url
Mage::toCsv('/tmp/orders.csv', Mage::orders()->lazy(), ['increment_id', 'grand_total']);
foreach (Mage::csv('/tmp/prices.csv') as $row) {    // line by line, a file of any size
    Product::update($row['sku'], ['price' => $row['price']]);
}

Mage::http()->withToken($token)->post('https://api.example.com/orders', ['id' => 5])->json();
```

`Mage::http()` is [Laravel's client](https://laravel.com/docs/http-client), install it with `composer require illuminate/http`.

## Stores, queues, indexes

```php
Mage::asStore('german', fn () => Mage::view('My_Module::mail.phtml', ['name' => 'Anna']));  // its language and prices
Mage::asArea('adminhtml', fn () => ...);
Mage::stores();
Mage::websites();

Mage::queue('my.topic', $data);
Mage::lock('import', fn () => runImport());         // never twice at the same time, on all servers
Mage::reindex('catalog_product_price', [1, 2]);     // or everything: Mage::reindex()
Mage::cleanCache('config', 'full_page');
Mage::command('indexer:status');                    // bin/magento, gives what it printed
```

In a controller:

```php
return Mage::json(['ok' => true]);
return Mage::redirect('checkout/cart');
Mage::message('Saved');                             // or 'error' and others as the second parameter
Mage::session()->put('color', 'red');
Mage::session('color');
```

## Redirects, maintenance, cron

```php
use Mage\Url\Redirect;

Redirect::create('old-bag.html', 'new-bag.html');              // 301, for all stores
Redirect::create('sale', 'https://example.com/', 302, 'default');
Redirect::find('old-bag.html');
Redirect::delete('old-bag.html');

Mage::maintenance(true, ['203.0.113.5']);   // closed for all except this address
Mage::maintenance(false);
Mage::cronJobs();                           // code => group, schedule, class
Mage::runCron('sales_clean_quotes');        // one job, now
Mage::hasModule('Magento_Catalog');
```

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

Mage::price(5);                                     // $5.00
Mage::now()->subDays(7);                            // time of the shop, Carbon
Mage::encrypt('secret');                            // and decrypt(), with the key of the shop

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

```bash
composer require mage/mage:^3.0
```

| | 2.x | 3.0 |
|---|---|---|
| Products, orders, customers | a few functions | queries as in Laravel: `Mage::orders()->where(...)->latest()->get()` |
| Cart and order | an order for an invented customer | the real checkout of Magento, with address, shipping and payment |
| Database | MySQL | MySQL, MariaDB and PostgreSQL |
| Connection | a second one for Laravel | the one of Magento, with its transactions |
| Tests | none | 96, with both databases, before and after compilation |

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
