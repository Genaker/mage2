<?php
declare(strict_types=1);

namespace Mage\Mail;

use Magento\Framework\Mail\AddressConverter;
use Magento\Framework\Mail\EmailMessageInterfaceFactory;
use Magento\Framework\Mail\MimeInterface;
use Magento\Framework\Mail\MimeMessageInterfaceFactory;
use Magento\Framework\Mail\MimePartInterfaceFactory;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterfaceFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Mage::mail('anna@example.com')->subject('Hello')->html('<b>Hello</b>')->send();
 * Mage::mail('anna@example.com')->template('my_template', ['name' => 'Anna'])->send();
 */
class Mail
{
    private array $to = [];
    private array $cc = [];
    private array $bcc = [];
    private ?array $replyTo = null;
    private ?array $from = null;
    private string $subject = '';
    private ?array $body = null;
    private ?array $template = null;
    private array $files = [];

    /**
     * @param string|array $to 'anna@example.com', a list, or ['anna@example.com' => 'Anna']
     */
    public function __construct(string|array $to)
    {
        $this->to = self::addresses($to);
        if (!$this->to) {
            throw new \InvalidArgumentException('Nobody gets the e-mail');
        }
    }

    public function cc(string|array $to): self
    {
        $this->cc = self::addresses($to);

        return $this;
    }

    public function bcc(string|array $to): self
    {
        $this->bcc = self::addresses($to);

        return $this;
    }

    public function replyTo(string $email, ?string $name = null): self
    {
        $this->replyTo = [$email, $name];

        return $this;
    }

    /**
     * The "General contact" of the shop by default
     */
    public function from(string $email, ?string $name = null): self
    {
        $this->from = [$email, $name];

        return $this;
    }

    public function subject(string $subject): self
    {
        $this->subject = $subject;

        return $this;
    }

    public function text(string $text): self
    {
        $this->body = [$text, MimeInterface::TYPE_TEXT];

        return $this;
    }

    public function html(string $html): self
    {
        $this->body = [$html, MimeInterface::TYPE_HTML];

        return $this;
    }

    /**
     * A template of Magento, it has its own subject
     *
     * @param string|int $id name from email_templates.xml, or ID from Marketing > Email Templates
     */
    public function template(string|int $id, array $variables = []): self
    {
        $this->template = [$id, $variables];

        return $this;
    }

    /**
     * @param string|null $name name of the file in the e-mail
     */
    public function attach(string $file, ?string $name = null): self
    {
        if (!is_file($file)) {
            throw new \InvalidArgumentException(sprintf('There is no file %s', $file));
        }

        return $this->attachData((string)file_get_contents($file), $name ?? basename($file), mime_content_type($file) ?: null);
    }

    public function attachData(string $content, string $name, ?string $type = null): self
    {
        // Magento takes a file with the type of a text for the body of the e-mail and loses it
        $isText = in_array($type, [null, MimeInterface::TYPE_TEXT, MimeInterface::TYPE_HTML], true);
        $this->files[] = [$content, $name, $isText ? MimeInterface::TYPE_OCTET_STREAM : $type];

        return $this;
    }

    public function send(): void
    {
        $this->template ? $this->sendTemplate() : $this->sendBody();
    }

    private function sendTemplate(): void
    {
        if ($this->files || $this->body) {
            throw new \LogicException('A template cannot be sent together with a text or files');
        }
        $store = $this->storeId();
        $builder = \Mage::create(TransportBuilder::class)
            ->setTemplateIdentifier($this->template[0])
            ->setTemplateOptions(['area' => 'frontend', 'store' => $store])
            ->setTemplateVars($this->template[1])
            ->setFromByScope($this->from ? ['email' => $this->from[0], 'name' => $this->from[1]] : 'general', $store);
        foreach (['To' => $this->to, 'Cc' => $this->cc] as $type => $people) {
            foreach ($people as [$email, $name]) {
                $builder->{'add' . $type}($email, (string)$name);
            }
        }
        foreach ($this->bcc as [$email]) {
            $builder->addBcc($email);
        }
        if ($this->replyTo) {
            $builder->setReplyTo(...$this->replyTo);
        }
        $builder->getTransport()->sendMessage();
    }

    private function sendBody(): void
    {
        if ($this->body === null) {
            throw new \LogicException('The e-mail is empty, use text(), html() or template()');
        }
        $parts = \Mage::get(MimePartInterfaceFactory::class);
        $list = [$parts->create(['content' => $this->body[0], 'type' => $this->body[1]])];
        foreach ($this->files as [$content, $name, $type]) {
            $list[] = $parts->create([
                'content' => $content,
                'type' => $type,
                'fileName' => $name,
                'disposition' => MimeInterface::DISPOSITION_ATTACHMENT,
                'encoding' => MimeInterface::ENCODING_BASE64,
            ]);
        }
        $store = $this->storeId();
        $from = $this->from ?? [
            \Mage::config('trans_email/ident_general/email', null, $store),
            \Mage::config('trans_email/ident_general/name', null, $store),
        ];
        $convert = static fn (array $people) => array_map(
            static fn ($person) => \Mage::get(AddressConverter::class)->convert($person[0], $person[1]),
            $people
        );
        $message = \Mage::get(EmailMessageInterfaceFactory::class)->create([
            'body' => \Mage::get(MimeMessageInterfaceFactory::class)->create(['parts' => $list]),
            'subject' => $this->subject,
            'from' => $convert([$from]),
            'to' => $convert($this->to),
            'cc' => $convert($this->cc),
            'bcc' => $convert($this->bcc),
            'replyTo' => $convert($this->replyTo ? [$this->replyTo] : []),
        ]);
        \Mage::get(TransportInterfaceFactory::class)->create(['message' => $message])->sendMessage();
    }

    private function storeId(): int
    {
        return (int)\Mage::store()->getId()
            ?: (int)\Mage::get(StoreManagerInterface::class)->getDefaultStoreView()->getId();
    }

    private static function addresses(string|array $people): array
    {
        $result = [];
        foreach ((array)$people as $email => $name) {
            [$email, $name] = is_int($email) ? [$name, null] : [$email, $name];
            // Magento only writes a wrong address to the log
            if (!filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)) {
                throw new \InvalidArgumentException(sprintf('"%s" is not an e-mail', $email));
            }
            $result[] = [$email, $name];
        }

        return $result;
    }
}
