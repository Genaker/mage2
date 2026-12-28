<?php
declare(strict_types=1);

namespace Mage\Core;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Mage\Files\Files;
use Mage\Mail\Mail;
use Mage\Session\Session;
use Magento\Framework\App\Area;
use Magento\Framework\App\Cache\Manager as CacheManager;
use Magento\Framework\App\MaintenanceMode;
use Magento\Framework\App\State;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Message\ManagerInterface as MessageManager;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\LayoutInterface;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Everything around the shop itself: e-mail, files, queues, indexers and so on
 */
trait System
{
    private static array $emulatedStores = [];

    // ---------------------------------------------------------------- mail, files, session

    /**
     * Mage::mail('anna@example.com')->subject('Hello')->text('Hello, Anna')->send()
     */
    public static function mail(string|array $to): Mail
    {
        return new Mail($to);
    }

    /**
     * Mage::files('media')->put('my/a.txt', 'text')
     */
    public static function files(string $folder = 'var'): Files
    {
        return new Files($folder);
    }

    /**
     * Mage::session()->put('color', 'red'), Mage::session('color')
     */
    public static function session(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? new Session() : Session::get($key, $default);
    }

    /**
     * Laravel's HTTP client: Mage::http()->withToken('...')->post('https://api.example.com/orders', [...])->json()
     */
    public static function http(): \Illuminate\Http\Client\Factory
    {
        if (!class_exists(\Illuminate\Http\Client\Factory::class)) {
            throw new \LogicException('Install the HTTP client first: composer require illuminate/http');
        }

        return \Mage::get(\Illuminate\Http\Client\Factory::class);
    }

    // ---------------------------------------------------------------- answers of a controller

    public static function json(mixed $data, int $status = 200): \Magento\Framework\Controller\Result\Json
    {
        return \Mage::get(ResultFactory::class)->create(ResultFactory::TYPE_JSON)
            ->setHttpResponseCode($status)->setData($data);
    }

    /**
     * Mage::redirect('checkout/cart')
     */
    public static function redirect(string $path, array $params = []): \Magento\Framework\Controller\Result\Redirect
    {
        return \Mage::get(ResultFactory::class)->create(ResultFactory::TYPE_REDIRECT)->setPath($path, $params);
    }

    /**
     * A message on the next page
     *
     * @param string $type success, notice, warning or error
     */
    public static function message(string $text, string $type = 'success'): void
    {
        if (!in_array($type, ['success', 'notice', 'warning', 'error'], true)) {
            throw new \InvalidArgumentException('The type of the message is success, notice, warning or error');
        }
        \Mage::get(MessageManager::class)->{'add' . ucfirst($type) . 'Message'}($text);
    }

    /**
     * HTML of a template: Mage::view('My_Module::hello.phtml', ['name' => 'Anna']), there it is $name or $block->getName()
     */
    public static function view(string $template, array $data = []): string
    {
        return \Mage::get(LayoutInterface::class)->createBlock(Template::class)
            ->addData($data)->setTemplate($template)->assign($data)->toHtml();
    }

    // ---------------------------------------------------------------- stores

    /**
     * @return Collection<string, \Magento\Store\Api\Data\StoreInterface> by the code
     */
    public static function stores(): Collection
    {
        return new Collection(\Mage::get(StoreManagerInterface::class)->getStores(false, true));
    }

    /**
     * @return Collection<string, \Magento\Store\Api\Data\WebsiteInterface> by the code
     */
    public static function websites(): Collection
    {
        return new Collection(\Mage::get(StoreManagerInterface::class)->getWebsites(false, true));
    }

    /**
     * Runs the function as if the visitor were in this store: its language, design, prices and settings
     */
    public static function asStore(int|string $store, callable $callback, string $area = Area::AREA_FRONTEND): mixed
    {
        $emulation = \Mage::get(Emulation::class);
        $next = [(int)\Mage::store($store)->getId(), $area, true];
        // Magento has only one level, so the outer store is left and started again
        if (self::$emulatedStores) {
            $emulation->stopEnvironmentEmulation();
        }
        self::$emulatedStores[] = $next;
        $emulation->startEnvironmentEmulation(...$next);
        try {
            return $callback();
        } finally {
            $emulation->stopEnvironmentEmulation();
            array_pop(self::$emulatedStores);
            if (self::$emulatedStores) {
                $emulation->startEnvironmentEmulation(...end(self::$emulatedStores));
            }
        }
    }

    /**
     * @param string $area frontend, adminhtml, crontab ...
     */
    public static function asArea(string $area, callable $callback): mixed
    {
        return \Mage::get(State::class)->emulateAreaCode($area, $callback);
    }

    // ---------------------------------------------------------------- values

    /**
     * Price with the currency of the store: Mage::price(5) is "$5.00"
     */
    public static function price(float $amount, int|string|null $store = null): string
    {
        return \Mage::get(PriceCurrencyInterface::class)
            ->format($amount, false, PriceCurrencyInterface::DEFAULT_PRECISION, $store);
    }

    /**
     * Time of the shop, a Carbon object: Mage::now()->subDays(7)
     */
    public static function now(): Carbon
    {
        return Carbon::now(\Mage::get(TimezoneInterface::class)->getConfigTimezone());
    }

    /**
     * With the key of the shop from app/etc/env.php
     */
    public static function encrypt(string $value): string
    {
        return \Mage::get(EncryptorInterface::class)->encrypt($value);
    }

    public static function decrypt(string $value): string
    {
        return \Mage::get(EncryptorInterface::class)->decrypt($value);
    }

    // ---------------------------------------------------------------- work in the background

    /**
     * Sends a message to a queue, the topic is from communication.xml
     */
    public static function queue(string $topic, mixed $data): void
    {
        \Mage::get(PublisherInterface::class)->publish($topic, $data);
    }

    /**
     * Runs the function only when nobody else runs it, on all servers of the shop
     *
     * @param int $wait how many seconds to wait for the other one
     */
    public static function lock(string $name, callable $callback, int $wait = 0): mixed
    {
        $locks = \Mage::get(LockManagerInterface::class);
        if (!$locks->lock($name, $wait)) {
            throw new \RuntimeException(sprintf('"%s" is running already', $name));
        }
        try {
            return $callback();
        } finally {
            $locks->unlock($name);
        }
    }

    /**
     * Mage::reindex() is everything, Mage::reindex('catalog_product_price') one indexer,
     * Mage::reindex('catalog_product_price', [1, 2]) only these products
     */
    public static function reindex(string|array|null $indexers = null, array $ids = []): void
    {
        $indexers ??= array_keys(\Mage::get(\Magento\Framework\Indexer\ConfigInterface::class)->getIndexers());
        foreach ((array)$indexers as $indexer) {
            $model = \Mage::get(IndexerRegistry::class)->get($indexer);
            $ids ? $model->reindexList($ids) : $model->reindexAll();
        }
    }

    /**
     * Mage::cleanCache('config', 'full_page'), everything without names
     */
    public static function cleanCache(string ...$types): void
    {
        $manager = \Mage::get(CacheManager::class);
        $unknown = array_diff($types, $manager->getAvailableTypes());
        if ($unknown) {
            throw new \InvalidArgumentException(sprintf(
                'There is no cache "%s". Possible: %s',
                implode(', ', $unknown),
                implode(', ', $manager->getAvailableTypes())
            ));
        }
        $manager->clean($types ?: $manager->getAvailableTypes());
    }

    /**
     * Runs bin/magento and gives what it printed: Mage::command('indexer:status')
     *
     * @param string ...$arguments every one is passed as it is, without a shell
     */
    public static function command(string $name, string ...$arguments): string
    {
        $process = new Process(
            [(new PhpExecutableFinder())->find() ?: 'php', '-d', 'memory_limit=' . ini_get('memory_limit'),
                BP . '/bin/magento', $name, '--no-ansi', '--no-interaction', ...$arguments],
            BP,
            null,
            null,
            null
        );
        $process->run();
        if (!$process->isSuccessful()) {
            throw new \RuntimeException(trim($process->getErrorOutput() . $process->getOutput()) ?: 'The command failed');
        }

        return $process->getOutput();
    }

    // ---------------------------------------------------------------- the shop as a program

    /**
     * Mage::maintenance(true, ['203.0.113.5']) closes the shop for all except these addresses,
     * Mage::maintenance(false) opens it, Mage::maintenance() says whether it is closed
     */
    public static function maintenance(?bool $on = null, array $except = []): bool
    {
        $mode = \Mage::get(MaintenanceMode::class);
        if ($on !== null) {
            if ($on && $except) {
                $mode->setAddresses(implode(',', $except));
            }
            $mode->set($on);
        }

        return $mode->isOn();
    }

    /**
     * @return Collection code => ['group', 'schedule', 'class', 'method']
     */
    public static function cronJobs(): Collection
    {
        $jobs = [];
        foreach (\Mage::get(\Magento\Cron\Model\ConfigInterface::class)->getJobs() as $group => $list) {
            foreach ($list as $code => $job) {
                if (isset($job['instance'], $job['method'])) {
                    $jobs[$code] = [
                        'group' => $group,
                        'schedule' => $job['schedule']
                            ?? (isset($job['config_path']) ? \Mage::config($job['config_path']) : null),
                        'class' => $job['instance'],
                        'method' => $job['method'],
                    ];
                }
            }
        }

        return (new Collection($jobs))->sortKeys();
    }

    /**
     * Runs one job of cron now: Mage::runCron('sales_clean_quotes')
     */
    public static function runCron(string $code): void
    {
        $job = self::cronJobs()->get($code) ?? throw new \InvalidArgumentException("There is no cron job \"$code\"");
        self::asArea(Area::AREA_CRONTAB, static function () use ($job, $code) {
            // some jobs read their own row of the schedule
            $schedule = \Mage::create(\Magento\Cron\Model\Schedule::class)->setJobCode($code);
            \Mage::get($job['class'])->{$job['method']}($schedule);
        });
    }

    /**
     * @return Collection<int, string> modules that are switched on
     */
    public static function modules(): Collection
    {
        return new Collection(\Mage::get(ModuleListInterface::class)->getNames());
    }

    public static function hasModule(string $name): bool
    {
        return \Mage::get(ModuleListInterface::class)->has($name);
    }

    // ---------------------------------------------------------------- CSV

    /**
     * Rows of a CSV file one by one: foreach (Mage::csv('prices.csv') as $row) { $row['sku'] ... }
     */
    public static function csv(string $file, string $separator = ','): \Illuminate\Support\LazyCollection
    {
        return \Mage\Support\Csv::read($file, $separator);
    }

    /**
     * Mage::toCsv('orders.csv', Mage::orders()->lazy(), ['increment_id', 'grand_total'])
     */
    public static function toCsv(string $file, iterable $rows, ?array $columns = null, string $separator = ','): int
    {
        return \Mage\Support\Csv::write($file, $rows, $columns, $separator);
    }
}
