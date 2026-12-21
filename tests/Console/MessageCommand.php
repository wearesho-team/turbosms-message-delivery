<?php

namespace Wearesho\Delivery\TurboSms\Tests\Console;

use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableStyle;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;
use Wearesho\Delivery;

class MessageCommand extends Command
{
    protected static $defaultName = 'message';

    protected string $text;
    protected array $recipients = [];

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription("TurboSMS Send message");
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        parent::execute($input, $output);

        $messages = array_map(
            fn(string $recipient): Delivery\Message => new Delivery\Message(
                $this->text,
                $recipient
            ),
            $this->recipients
        );
        $attempts = array_map(fn($message) => new Delivery\Attempt(bin2hex(random_bytes(16)), $message), $messages);
        $request = new Delivery\Request($this->client->scope(), bin2hex(random_bytes(16)), ...$attempts);
        foreach ($this->client->submit($request) as $result) {
            $this->writeResult($output, $result);
        }

        return static::SUCCESS;
    }

    protected function writeResult(OutputInterface $output, Delivery\SubmissionResult $result): void
    {
        $output->writeln("Attempt " . $result->attemptId);
        $output->writeln("Status: " . $result->status->value);
        $output->writeln("ID: " . $result->gatewayId);
        $output->writeln("Reason: " . $result->reason);
    }

    protected function interact(InputInterface $input, OutputInterface $output)
    {
        parent::interact($input, $output);
        $q = new QuestionHelper();
        $question = new Question("Enter SMS text: ", "Hello, World! Привет, Мир!");
        $this->text = $q->ask($input, $output, $question);

        $recipientQuestion = new Question("Recipient: ");
        $recipientQuestion->setValidator(function ($value) {
            if (!preg_match('/^\+?(?:38)?0(\d{9})$/', $value)) {
                throw new \RuntimeException("Invalid Format");
            }
            return $value;
        });
        do {
            $this->recipients[] = $q->ask($input, $output, $recipientQuestion);
        } while ($q->ask($input, $output, new ConfirmationQuestion("One more? [y/n] ")));
    }
}
