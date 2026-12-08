import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { formatKes } from '@/lib/money';
import { index as calculatorIndex } from '@/routes/calculator';
import { index as mattersIndex } from '@/routes/matters';

type Stats = {
    clients: number;
    open_matters: number;
    billed_cents: number;
    outstanding_cents: number;
};

export default function Dashboard({ stats }: { stats: Stats }) {
    return (
        <>
            <Head title="Dashboard" />
            <div className="space-y-6 p-4 md:p-6">
                <Heading
                    title="Overview"
                    description="Receivables for this firm. The full dashboard is served by the API."
                />
                <div className="grid gap-4 md:grid-cols-4">
                    <Stat label="Clients" value={String(stats.clients)} />
                    <Stat
                        label="Open matters"
                        value={String(stats.open_matters)}
                    />
                    <Stat
                        label="Billed"
                        value={formatKes(stats.billed_cents)}
                    />
                    <Stat
                        label="Outstanding"
                        value={formatKes(stats.outstanding_cents)}
                    />
                </div>
                <p className="text-sm text-muted-foreground">
                    <Link href={mattersIndex()} className="underline">
                        Matters
                    </Link>{' '}
                    ·{' '}
                    <Link href={calculatorIndex()} className="underline">
                        Fee calculator
                    </Link>
                </p>
            </div>
        </>
    );
}

function Stat({ label, value }: { label: string; value: string }) {
    return (
        <Card>
            <CardHeader>
                <CardDescription>{label}</CardDescription>
                <CardTitle className="text-2xl tabular-nums">{value}</CardTitle>
            </CardHeader>
            <CardContent />
        </Card>
    );
}