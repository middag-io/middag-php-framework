<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\ArgumentResolver;

use DateTimeInterface;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Middag\Framework\Shared\Date\IsoDateGrammar;
use Middag\Framework\Shared\Date\UtcInputTimeZoneProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapDateTime;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\DateTimeValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Symfony's resolver of the date of an address, which answers 404 also for a
 * date or a time that does not exist. PHP moves such a value to another day
 * (`2026-02-30` becomes March 2), so the page of a wrong address would open.
 *
 * Everything else is Symfony's: what it accepts, the `@N` timestamp and
 * `#[MapDateTime]`, whose format already refuses a date that does not exist.
 *
 * @internal
 */
final readonly class RouteDateValueResolver implements ValueResolverInterface
{
    private const string ISO_SHAPE = '/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,9})?)?(?:Z|[+-]\d{2}:\d{2})?)?$/D';

    public function __construct(
        private DateTimeValueResolver $dates,
        private ?InputTimeZoneProviderInterface $timeZones = null,
    ) {}

    /**
     * @return iterable<mixed>
     */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if (is_a((string) $argument->getType(), DateTimeInterface::class, true)
            && !$this->declaresFormat($argument)
            && !$this->exists($request->attributes->get($argument->getName()))) {
            throw new NotFoundHttpException(sprintf('Invalid date given for parameter "%s".', $argument->getName()));
        }

        return $this->dates->resolve($request, $argument);
    }

    private function declaresFormat(ArgumentMetadata $argument): bool
    {
        $attribute = $argument->getAttributes(MapDateTime::class, ArgumentMetadata::IS_INSTANCEOF)[0] ?? null;

        return $attribute instanceof MapDateTime && $attribute->format !== null;
    }

    /**
     * False only for a text that names a date or a time that is not in the
     * calendar. A text that is no date at all is left for Symfony to refuse.
     */
    private function exists(mixed $value): bool
    {
        // Digits alone are a timestamp.
        if (!is_string($value) || $value === '' || ctype_digit($value)) {
            return true;
        }

        if (preg_match(self::ISO_SHAPE, $value) === 1) {
            return IsoDateGrammar::read($value, ($this->timeZones ?? new UtcInputTimeZoneProvider())->inputTimeZone()) !== null;
        }

        return date_parse($value)['warning_count'] === 0;
    }
}
