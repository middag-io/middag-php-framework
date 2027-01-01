<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Language\App\src;

use Middag\Framework\Form\Renderer\RendererRegistry;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Gives the test what any service of the application receives. */
#[AsCommand('services')]
final class Services extends Command
{
    public static ?self $received = null;

    public function __construct(
        public readonly TranslatorInterface $translator,
        public readonly RendererRegistry $renderers,
        public readonly LabelForm $form,
        public readonly InputTimeZoneProviderInterface $zone,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        self::$received = $this;

        return Command::SUCCESS;
    }
}
