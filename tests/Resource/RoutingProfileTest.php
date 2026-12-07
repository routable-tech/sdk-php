<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\CardBrand;
use Routable\Enum\CardSource;
use Routable\Enum\DeclineCategory;
use Routable\Enum\PaymentType;
use Routable\Enum\RoutingStrategy;
use Routable\Exception\UnexpectedValueException;
use Routable\Resource\RoutingCandidate;
use Routable\Resource\RoutingProfile;
use Routable\Tests\Support\Fixture;

final class RoutingProfileTest extends TestCase
{
    public function testFullProfile(): void
    {
        $data = Fixture::json('routing_profile');
        $profile = RoutingProfile::fromArray($data);

        self::assertSame('rp_9xK2mN4pQ7rS1tUv3wY6zB8c', $profile->id);
        self::assertSame('EU cards', $profile->name);
        self::assertTrue($profile->isDefault);
        self::assertSame(4, $profile->version);
        self::assertSame('2026-10-11T09:30:00+00:00', $profile->updatedAt->format(\DATE_ATOM));
        self::assertFalse($profile->livemode);
        self::assertSame($data, $profile->raw);
        self::assertCount(2, $profile->rules);

        $rule = $profile->rules[0];
        self::assertSame('EU Visa and Mastercard', $rule->name);
        $when = $rule->when;
        self::assertSame(['EUR', 'GBP'], $when->currency);
        self::assertSame([CardBrand::Visa, CardBrand::Mastercard], $when->brand);
        self::assertSame(100, $when->amountMin);
        self::assertSame(500000, $when->amountMax);
        self::assertSame(['DE', 'FR'], $when->binCountry);
        self::assertSame(['US'], $when->binCountryNot);
        self::assertSame(['DE'], $when->ipCountry);
        self::assertSame(['RU'], $when->ipCountryNot);
        self::assertTrue($when->ipMatchesCard);
        self::assertSame([PaymentType::OneOff, PaymentType::Cit], $when->paymentType);
        self::assertSame([CardSource::Entered, CardSource::ApplePay], $when->cardSource);
        self::assertFalse($when->matchesEverything());
        self::assertSame($rule->raw['when'], $when->raw);
        self::assertSame(Fixture::json('routing_profile'), $profile->raw, 'the rule\'s raw is part of the profile\'s');

        self::assertSame(RoutingStrategy::Weighted, $rule->candidates->strategy);
        self::assertSame(
            [['mid_4Gh7kL2mN9pQ3rTx8vW1yZ5a', 70], ['mid_7Jk2mN5pQ8rS1tUv4wX6yZ9b', 30]],
            array_map(static fn(RoutingCandidate $c) => [$c->id, $c->weight], $rule->candidates->mids),
        );

        $fallback = $profile->rules[1];
        self::assertSame(RoutingStrategy::Priority, $fallback->candidates->strategy);
        self::assertNull($fallback->candidates->mids[0]->weight, 'no weight with priority');
        self::assertTrue($fallback->when->matchesEverything());

        $cascade = $profile->cascade;
        self::assertTrue($cascade->enabled);
        self::assertSame(3, $cascade->maxAttempts);
        self::assertSame(45, $cascade->timeBudgetSeconds);
        self::assertSame([DeclineCategory::SoftDecline, DeclineCategory::IssuerUnavailable, DeclineCategory::ProcessingError], $cascade->retryOn);
        self::assertFalse($cascade->retryOnInsufficientFunds);
        self::assertTrue($cascade->skipSameAcquirer);

        self::assertSame(5, $profile->cascadeLimits->maxAttempts);
        self::assertSame(10, $profile->cascadeLimits->minTimeBudgetSeconds);
        self::assertSame(90, $profile->cascadeLimits->maxTimeBudgetSeconds);
    }

    public function testMinimalProfile(): void
    {
        $profile = RoutingProfile::fromArray(Fixture::json('routing_profile_minimal'));

        self::assertFalse($profile->isDefault);
        self::assertTrue($profile->livemode);
        self::assertSame('2026-10-01T08:00:00.123456+00:00', $profile->updatedAt->format('Y-m-d\TH:i:s.uP'));

        $when = $profile->rules[0]->when;
        self::assertSame([], $when->currency);
        self::assertSame([], $when->brand);
        self::assertNull($when->amountMin);
        self::assertNull($when->amountMax);
        self::assertSame([], $when->binCountry);
        self::assertSame([], $when->binCountryNot);
        self::assertSame([], $when->ipCountry);
        self::assertSame([], $when->ipCountryNot);
        self::assertNull($when->ipMatchesCard);
        self::assertSame([], $when->paymentType);
        self::assertSame([], $when->cardSource);
        self::assertTrue($when->matchesEverything());

        self::assertFalse($profile->cascade->enabled);
        self::assertSame([], $profile->cascade->retryOn);
    }

    /**
     * @return iterable<string, array{bool|null, bool}>
     */
    public static function ipMatchesCardValues(): iterable
    {
        yield 'true is a condition' => [true, false];
        yield 'false is a condition too' => [false, false];
        yield 'null is none' => [null, true];
    }

    #[DataProvider('ipMatchesCardValues')]
    public function testIpMatchesCardAloneIsACondition(?bool $value, bool $matchesEverything): void
    {
        $data = Fixture::set(Fixture::json('routing_profile_minimal'), 'rules.0.when', ['ip_matches_card' => $value]);
        $when = RoutingProfile::fromArray($data)->rules[0]->when;

        self::assertSame($value, $when->ipMatchesCard);
        self::assertSame($matchesEverything, $when->matchesEverything());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function newerConditions(): iterable
    {
        yield 'a condition this SDK does not know' => [['bin_bank' => ['Example Bank']], false];
        yield 'an unknown one with a scalar' => [['risk_score_max' => 40], false];
        yield 'an unknown one left empty' => [['bin_bank' => []], true];
        yield 'an unknown one null' => [['bin_bank' => null], true];
    }

    /**
     * @param array<string, mixed> $when
     */
    #[DataProvider('newerConditions')]
    public function testNewerConditionsCount(array $when, bool $matchesEverything): void
    {
        $data = Fixture::set(Fixture::json('routing_profile_minimal'), 'rules.0.when', $when);

        self::assertSame($matchesEverything, RoutingProfile::fromArray($data)->rules[0]->when->matchesEverything());
    }

    public function testMissingWhenMatchesEverything(): void
    {
        $data = Fixture::json('routing_profile_minimal');
        $rules = $data['rules'];
        self::assertIsArray($rules);
        self::assertIsArray($rules[0]);
        unset($rules[0]['when']);
        $data['rules'] = $rules;

        self::assertTrue(RoutingProfile::fromArray($data)->rules[0]->when->matchesEverything());
    }

    public function testUnknownValuesReadAsUnknown(): void
    {
        $data = Fixture::json('routing_profile');
        $data = Fixture::set($data, 'rules.0.when.brand', ['visa', 'elo']);
        $data = Fixture::set($data, 'rules.0.when.payment_type', ['recurring']);
        $data = Fixture::set($data, 'rules.0.when.card_source', ['cash_app']);
        $data = Fixture::set($data, 'rules.0.candidates.strategy', 'least_cost');
        $data = Fixture::set($data, 'cascade.retry_on', ['soft_decline', 'network_timeout']);
        $profile = RoutingProfile::fromArray($data);

        $rule = $profile->rules[0];
        self::assertSame([CardBrand::Visa, CardBrand::Unknown], $rule->when->brand);
        self::assertSame([PaymentType::Unknown], $rule->when->paymentType);
        self::assertSame([CardSource::Unknown], $rule->when->cardSource);
        self::assertSame(RoutingStrategy::Unknown, $rule->candidates->strategy);
        self::assertSame('least_cost', $rule->candidates->raw['strategy']);
        self::assertSame([DeclineCategory::SoftDecline, DeclineCategory::Unknown], $profile->cascade->retryOn);
        self::assertSame(['soft_decline', 'network_timeout'], $profile->cascade->raw['retry_on']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidProfiles(): iterable
    {
        foreach (['id', 'name', 'is_default', 'rules', 'cascade', 'max_cards', 'default_expires_in', 'version', 'updated_at', 'livemode', 'cascade_limits'] as $required) {
            yield 'missing ' . $required => [Fixture::with('routing_profile', [], [$required]), $required, 'is missing'];
        }
        $full = Fixture::json('routing_profile');
        yield 'int name' => [Fixture::with('routing_profile', ['name' => 3]), 'name', 'must be a string, got int'];
        yield 'string version' => [Fixture::with('routing_profile', ['version' => '4']), 'version', 'must be an integer, got string'];
        yield 'rule without a name' => [Fixture::set($full, 'rules.1.name', null), 'rules[1].name', 'is missing'];
        yield 'rule without candidates' => [Fixture::set($full, 'rules.0.candidates', null), 'rules[0].candidates', 'is missing'];
        yield 'candidates without a strategy' => [Fixture::set($full, 'rules.0.candidates.strategy', null), 'rules[0].candidates.strategy', 'is missing'];
        yield 'candidate without an id' => [Fixture::set($full, 'rules.0.candidates.mids.1.id', null), 'rules[0].candidates.mids[1].id', 'is missing'];
        yield 'string weight' => [Fixture::set($full, 'rules.0.candidates.mids.0.weight', '70'), 'rules[0].candidates.mids[0].weight', 'must be an integer, got string'];
        yield 'currency not a list' => [Fixture::set($full, 'rules.0.when.currency', 'EUR'), 'rules[0].when.currency', 'must be a list, got string'];
        yield 'brand entry not a string' => [Fixture::set($full, 'rules.0.when.brand', ['visa', 1]), 'rules[0].when.brand[1]', 'must be a string, got int'];
        yield 'string amount_min' => [Fixture::set($full, 'rules.0.when.amount_min', '100'), 'rules[0].when.amount_min', 'must be an integer, got string'];
        yield 'string ip_matches_card' => [Fixture::set($full, 'rules.0.when.ip_matches_card', 'yes'), 'rules[0].when.ip_matches_card', 'must be a boolean, got string'];
        yield 'cascade without max_attempts' => [Fixture::set($full, 'cascade.max_attempts', null), 'cascade.max_attempts', 'is missing'];
        yield 'cascade without retry_on' => [Fixture::set($full, 'cascade.retry_on', null), 'cascade.retry_on', 'is missing'];
        yield 'limits without max_time_budget_seconds' => [Fixture::set($full, 'cascade_limits.max_time_budget_seconds', null), 'cascade_limits.max_time_budget_seconds', 'is missing'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidProfiles')]
    public function testInvalidProfileNamesTheField(array $data, string $field, string $problem): void
    {
        try {
            RoutingProfile::fromArray($data);
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertSame($field, $e->field);
            self::assertSame($problem, $e->problem);
        }
    }
}
