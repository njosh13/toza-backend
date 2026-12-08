<?php

declare(strict_types=1);

use App\Domain\Aro\Engine\Band;
use App\Domain\Aro\Engine\Computations\FlatComputation;
use App\Domain\Aro\Engine\Computations\PerUnitComputation;
use App\Domain\Aro\Engine\Computations\TieredComputation;
use App\Domain\Aro\Engine\Computed;
use App\Domain\Aro\Engine\FeeBound;
use App\Domain\Aro\Engine\FolioCounter;
use App\Domain\Aro\Engine\Posture;
use App\Domain\Aro\Engine\PostureMultiplier;
use App\Domain\Aro\Engine\PostureTable;
use App\Domain\Tax\Vat\VatCalculator;
use App\Domain\Tax\Vat\WithholdingTaxCalculator;
use Brick\Money\Money;
use Carbon\CarbonImmutable;

describe('FolioCounter — para 17', function () {
    it('counts no folios in empty text', fn () => expect(FolioCounter::folios(''))->toBe(0));
    it('counts 100 words as one folio', fn () => expect(FolioCounter::folios(str_repeat('word ', 100)))->toBe(1));
    it('counts any part of a folio as one folio', fn () => expect(FolioCounter::folios(str_repeat('word ', 101)))->toBe(2));
    it('counts 250 words as three folios', fn () => expect(FolioCounter::folios(str_repeat('word ', 250)))->toBe(3));
    it('counts "Kshs. 25,564" as one word', fn () => expect(FolioCounter::words('Kshs. 25,564'))->toBe(1));
});


describe('Para 6 deemed agreement', function () {
    it('is one calendar month after delivery', fn () => expect(CarbonImmutable::parse('2026-03-15')->addMonthNoOverflow()->toDateString())->toBe('2026-04-15'));
    it('clamps at month end', fn () => expect(CarbonImmutable::parse('2026-01-31')->addMonthNoOverflow()->toDateString())->toBe('2026-02-28'));
});

describe('Para 11 objection deadline', function () {
    it('is 14 days after the certificate', fn () => expect(CarbonImmutable::parse('2026-05-01')->addDays(14)->toDateString())->toBe('2026-05-15'));
});

describe('Computed provenance', function () {
    it('produces an ordered, cited step list', function () {
        $c = Computed::zero()
            ->add('Sch 1 band 1', '2% × KES 1,000,000', Money::of(20_000, 'KES'))
            ->replace('Sch 1 band 1 floor', 'or KES 35,000 whichever is higher', Money::of(35_000, 'KES'));

        expect($c->provenance())->toContain('Sch 1 band 1')
            ->and($c->provenance())->toContain('35,000');
    });
});

describe('VAT / WHT — §8', function () {
    it('computes the worked invoice', function () {
        $taxable = VatCalculator::taxable(Money::of(100_000, 'KES'), Money::of(5_000, 'KES'));
        $vat = VatCalculator::vat($taxable);
        expect((float) $taxable->getAmount()->toFloat())->toBe(105_000.0)
            ->and((float) $vat->getAmount()->toFloat())->toBe(16_800.0)
            ->and((float) $taxable->plus($vat)->plus(Money::of(20_000, 'KES'))->getAmount()->toFloat())->toBe(141_800.0);
    });

    it('expects 5% WHT from withholding agents', function () {
        expect((float) WithholdingTaxCalculator::expected(Money::of(105_000, 'KES'), true)->getAmount()->toFloat())->toBe(5_250.0);
    });

    it('expects no WHT below the monthly threshold', function () {
        expect(WithholdingTaxCalculator::expected(Money::of(20_000, 'KES'), true)->isZero())->toBeTrue();
    });

    it('expects no WHT from non-agents', function () {
        expect(WithholdingTaxCalculator::expected(Money::of(105_000, 'KES'), false)->isZero())->toBeTrue();
    });

    it('zero-rates exempt clients with tax type A', function () {
        expect(VatCalculator::vat(Money::of(105_000, 'KES'), exempt: true)->isZero())->toBeTrue()
            ->and(VatCalculator::taxTypeCode(false, true))->toBe('A')
            ->and(VatCalculator::taxTypeCode(true, false))->toBe('D');
    });
});

describe('Computation guards', function () {
    $bands = fn () => [
        new Band(Money::of(0, 'KES'), Money::of(500_000, 'KES'), Money::of(75_000, 'KES'), null, null),
        new Band(Money::of(500_000, 'KES'), Money::of(1_000_000, 'KES'), Money::of(120_000, 'KES'), null, null),
        new Band(Money::of(1_000_000, 'KES'), null, null, '0.02', null),
    ];

    it('rejects a zero basis on a tiered scale', function () use ($bands) {
        (new TieredComputation('Sch 6', $bands()))->compute(Money::zero('KES'));
    })->throws(InvalidArgumentException::class, 'positive subject-matter value');

    it('carries a fixed bracket forward as one step', function () use ($bands) {
        $c = (new TieredComputation('Sch 6', $bands()))->compute(Money::of(3_000_000, 'KES'));

        expect($c->amount->getAmount()->toFloat())->toBe(160_000.0)
            ->and($c->steps)->toHaveCount(2)
            ->and($c->provenance())->toBe("Sch 6 band 2: fee as for KES\u{A0}1,000,000.00 = KES\u{A0}120,000.00; Sch 6 band 3: 2% × KES\u{A0}2,000,000.00 = KES\u{A0}40,000.00");
    });

    it('multiplies a flat fee by the quantity', function () {
        $c = (new FlatComputation('Sch 12 1(a)', Money::of(42_000, 'KES')))->compute(null, 3);

        expect($c->amount->getAmount()->toFloat())->toBe(126_000.0)
            ->and($c->bound)->toBe(FeeBound::Prescribed)
            ->and($c->provenance())->toBe("Sch 12 1(a): prescribed fee × 3 = KES\u{A0}126,000.00");
    });

    it('rejects a per-unit computation without a quantity', function () {
        (new PerUnitComputation('Sch 6 4(a)', 4, Money::of(1_100, 'KES'), Money::of(150, 'KES')))->compute(null, 0);
    })->throws(InvalidArgumentException::class, 'positive quantity');

    it('rejects a posture from the other table', function () {
        PostureMultiplier::apply(Computed::zero()->add('x', 'x', Money::of(100, 'KES')), Posture::Summary, PostureTable::Undefended);
    })->throws(InvalidArgumentException::class, 'belongs to item 1(b)');
});
