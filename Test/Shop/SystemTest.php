<?php
declare(strict_types=1);

namespace Mage\Test\Shop;

use Mage;
use Mage\Cms\Block;
use Mage\Cms\Page;
use Mage\Config\Config;

class SystemTest extends ShopTestCase
{
    protected function tearDown(): void
    {
        parent::tearDown();
        Config::reload();
    }

    public function testPagesAndBlocks(): void
    {
        Page::create(['identifier' => 'mage-about', 'title' => 'About', 'content' => '<p>{{store url="contact"}}</p>']);
        self::assertSame('About', Mage::page('mage-about')->getTitle());
        self::assertSame('<p>' . Mage::url('contact') . '</p>', Page::html('mage-about'));
        self::assertSame('Us', Page::update('mage-about', ['title' => 'Us'])->getTitle());
        self::assertSame([0], array_map('intval', Mage::page('mage-about')->getStores()), 'still in all stores');
        self::assertSame(1, Mage::pages()->where('identifier', 'mage-about')->count());
        Page::delete('mage-about');
        self::assertNull(Mage::page('mage-about'));

        Block::create(['identifier' => 'mage-block', 'title' => 'Block', 'content' => 'Hello']);
        self::assertSame('Hello', Block::html('mage-block'));
        self::assertSame(1, Mage::blocks()->where('identifier', 'mage-block')->count());
        $this->expectExceptionMessage('is not found');
        Block::html('mage-nothing');
    }

    public function testMail(): void
    {
        Mage::setConfig('system/smtp/disable', 0); // FakeTransport gets the e-mails, see bootstrap.php
        FakeTransport::$sent = []; // other tests make the shop send e-mails too
        $file = tempnam(sys_get_temp_dir(), 'mage');
        file_put_contents($file, 'secret content');
        Mage::mail(['anna@example.com' => 'Anna', 'bob@example.com'])->cc('cc@example.com')->from('shop@example.com', 'Shop')
            ->replyTo('reply@example.com')->subject('Ціна 5 €')->html('<b>Hello</b>')->attach($file, 'a.txt')->send();
        unlink($file);
        $message = array_pop(FakeTransport::$sent);
        self::assertSame(['anna@example.com', 'bob@example.com'], array_map(static fn ($a) => $a->getEmail(), $message->getTo()));
        self::assertSame('Anna', $message->getTo()[0]->getName());
        self::assertSame('shop@example.com', $message->getFrom()[0]->getEmail());
        self::assertSame('cc@example.com', $message->getCc()[0]->getEmail());
        self::assertSame('Ціна 5 €', $message->getSubject());
        $raw = $message->toString();
        self::assertStringContainsString('<b>Hello</b>', $raw);
        self::assertStringContainsString('a.txt', $raw);
        self::assertStringContainsString(base64_encode('secret content'), $raw);

        Mage::mail('anna@example.com')->text('Only text')->send();
        $message = array_pop(FakeTransport::$sent);
        self::assertSame(Mage::config('trans_email/ident_general/email'), $message->getFrom()[0]->getEmail());

        Mage::mail('anna@example.com')->template('contact_email_email_template', [
            'data' => new \Magento\Framework\DataObject(['name' => 'Anna Bond', 'comment' => 'Where is my order?']),
        ])->send();
        self::assertStringContainsString('Where is my order?', quoted_printable_decode(array_pop(FakeTransport::$sent)->toString()));
        try {
            Mage::mail('anna@example.com')->send();
            self::fail('An empty e-mail');
        } catch (\LogicException) {
            self::assertCount(0, FakeTransport::$sent);
        }
        $this->expectExceptionMessage('"anna" is not an e-mail');
        Mage::mail('anna');
    }

    public function testFiles(): void
    {
        $files = Mage::files('media');
        $files->put('mage-test/a b.txt', 'one');
        try {
            $files->append('mage-test/a b.txt', ' two');
            self::assertSame('one two', $files->get('mage-test/a b.txt'));
            self::assertSame(7, $files->size('mage-test/a b.txt'));
            self::assertSame(Mage::getMediaURL() . 'mage-test/a%20b.txt', $files->url('mage-test/a b.txt'));
            $files->copy('mage-test/a b.txt', 'mage-test/in/c.txt');
            $files->move('mage-test/in/c.txt', 'mage-test/in/d.txt');
            self::assertSame(['mage-test/a b.txt'], $files->list('mage-test')->all());
            self::assertSame(['mage-test/a b.txt', 'mage-test/in/d.txt'], $files->list('mage-test', deep: true)->all());
            self::assertFileExists($files->path('mage-test/in/d.txt'));
        } finally {
            self::assertTrue($files->delete('mage-test'));
        }
        self::assertFalse($files->exists('mage-test'));
        self::assertFalse($files->delete('mage-test'));
        $this->expectException(\Magento\Framework\Exception\ValidatorException::class);
        $files->get('../../app/etc/env.php');
    }

    public function testWholeFolderIsNotDeleted(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Mage::files('media')->delete('/');
    }

    public function testSession(): void
    {
        Mage::session()->put('color', 'red');
        Mage::session()->put('zero', 0);
        self::assertSame('red', Mage::session('color'));
        self::assertSame(0, Mage::session('zero', 5));
        self::assertSame('red', Mage::session()->pull('color'));
        self::assertSame('blue', Mage::session('color', 'blue'));
        Mage::session()->flush();
        self::assertFalse(Mage::session()->has('zero'));
    }

    public function testHttp(): void
    {
        Mage::http()->fake(['api.example.com/*' => Mage::http()->response(['price' => 5])]);
        self::assertSame(5, Mage::http()->post('https://api.example.com/orders', ['sku' => 'cup'])->json('price'));
        Mage::http()->assertSent(static fn ($request) => $request['sku'] === 'cup');
    }

    public function testAnswersOfAController(): void
    {
        self::assertInstanceOf(\Magento\Framework\Controller\Result\Json::class, Mage::json(['a' => 1], 201));
        self::assertInstanceOf(\Magento\Framework\Controller\Result\Redirect::class, Mage::redirect('checkout/cart'));
        Mage::message('Saved');
        Mage::message('Oh', 'error');
        $messages = Mage::get(\Magento\Framework\Message\ManagerInterface::class)->getMessages(true);
        self::assertSame(['success' => 'Saved', 'error' => 'Oh'], array_reduce(
            $messages->getItems(),
            static fn ($all, $message) => $all + [$message->getType() => $message->getText()],
            []
        ));
        $this->expectException(\InvalidArgumentException::class);
        Mage::message('Hm', 'strange');
    }

    public function testView(): void
    {
        $html = Mage::view('Magento_Theme::html/title.phtml', ['page_heading' => 'Hello <Anna>', 'css_class' => 'big']);
        self::assertStringContainsString('Hello &lt;Anna&gt;', $html);
        self::assertStringContainsString('page-title-wrapper&#x20;big', $html);
    }

    public function testStores(): void
    {
        $code = Mage::stores()->keys()->first();
        self::assertSame($code, Mage::stores()[$code]->getCode());
        self::assertGreaterThan(0, Mage::websites()->count());
        $before = (int)Mage::store()->getId();
        $seen = Mage::asStore(0, static function () use ($code) {
            return [(int)Mage::store()->getId(), Mage::asStore($code, static fn () => Mage::store()->getCode()), (int)Mage::store()->getId()];
        }, 'adminhtml');
        self::assertSame([0, $code, 0], $seen, 'one store inside another');
        self::assertSame($before, (int)Mage::store()->getId());
        try {
            Mage::asStore($code, static fn () => throw new \DomainException('x'));
        } catch (\DomainException) {
            self::assertSame($before, (int)Mage::store()->getId());
        }
        $area = static fn () => Mage::get(\Magento\Framework\App\State::class)->getAreaCode();
        self::assertSame('adminhtml', Mage::asArea('adminhtml', $area));
        self::assertSame('frontend', $area());
    }

    public function testValues(): void
    {
        self::assertSame('$1,234.50', Mage::price(1234.5));
        self::assertSame(Mage::config('general/locale/timezone'), Mage::now()->getTimezone()->getName());
        self::assertEqualsWithDelta(time(), Mage::now()->getTimestamp(), 2);
        $secret = Mage::encrypt('password');
        self::assertNotSame('password', $secret);
        self::assertSame('password', Mage::decrypt($secret));
    }

    public function testQueue(): void
    {
        $count = static fn () => Mage::table('queue_message')->where('topic_name', 'media.gallery.synchronization')->count();
        $before = $count();
        Mage::queue('media.gallery.synchronization', ['a.jpg']);
        self::assertSame($before + 1, $count());
    }

    public function testLock(): void
    {
        $locks = Mage::get(\Magento\Framework\Lock\LockManagerInterface::class);
        self::assertSame(5, Mage::lock('mage_test', static function () use ($locks) {
            self::assertTrue($locks->isLocked('mage_test'));
            return 5;
        }));
        self::assertFalse($locks->isLocked('mage_test'));
    }

    public function testIndexAndCache(): void
    {
        $id = (int)Mage::product(self::SIMPLE)->getId();
        $rows = static fn () => Mage::table('catalog_product_index_price')->where('entity_id', $id)->count();
        $before = $rows();
        self::assertGreaterThan(0, $before);
        Mage::table('catalog_product_index_price')->where('entity_id', $id)->delete();
        Mage::reindex('catalog_product_price', [$id]);
        self::assertSame($before, $rows());

        Mage::cleanCache('config', 'layout');
        $this->expectExceptionMessageMatches('/no cache "nothing". Possible: .*config/');
        Mage::cleanCache('nothing');
    }

    public function testCommand(): void
    {
        self::assertStringContainsString('catalog_product_price', Mage::command('indexer:info'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no-such-command');
        Mage::command('no-such-command');
    }

    public function testCsv(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mage');
        try {
            $rows = [['sku' => 'a"b', 'text' => "two\nlines, and a comma \\"], ['sku' => '007', 'text' => '']];
            self::assertSame(2, Mage::toCsv($file, $rows));
            self::assertSame($rows, Mage::csv($file)->all());
            $query = Mage::orders()->latest()->limit(3);
            self::assertSame(3, Mage::toCsv($file, $query->lazy(), ['increment_id', 'status']));
            self::assertSame($query->pluck('increment_id')->all(), Mage::csv($file)->pluck('increment_id')->all());
            file_put_contents($file, "\xEF\xBB\xBFsku;price\na;5;6\n");
            $this->expectExceptionMessage('Row 2');
            Mage::csv($file, ';')->all();
        } finally {
            unlink($file);
        }
    }
}
