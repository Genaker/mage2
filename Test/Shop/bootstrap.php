<?php
// The tests use a real shop with the Magento sample data. Every test takes its changes back.
$root = getenv('MAGENTO_ROOT') ?: getcwd();
if (!is_file($root . '/app/bootstrap.php')) {
    exit("Start the tests in the folder of the shop, or set MAGENTO_ROOT\n");
}
require_once $root . '/app/bootstrap.php';
Mage::boot('frontend');
// the tests never send an e-mail
Mage::getObjectManager()->configure(['preferences' => [
    \Magento\Framework\Mail\TransportInterface::class => \Mage\Test\Shop\FakeTransport::class,
]]);
