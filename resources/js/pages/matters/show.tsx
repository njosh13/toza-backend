import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { formatKes } from '@/lib/money';
import { edit, index } from '@/routes/matters';

type Props = {
    matter: {
        id: string;
        title: string;
        reference: string | null;
        court_level_label: string;
        schedule: number | null;
        cause_number: string | null;
        description: string | null;
        value_cents: number | null;
        status: string;
        opened_on: string | null;
        client: { id: string; full_name: string };
    };
    bills: {
        id: string;
        number: string | null;
        status: string;
        version: number;
        total_cents: number;
        issued_on: string | null;
    }[];
    can: { update: boolean };
};

/** Billing now lives in the API (/api/v1/bills); this page only shows the matter and its bills. */
export default function MatterShow({ matter, bills, can }: Props) {
    return (
        <>
            <Head title={matter.title} />
            <div className="space-y-6 p-4 md:p-6">
                <Heading
                    title={matter.title}
                    description={`${matter.client.full_name} · ${matter.court_level_label}${matter.reference ? ` · ${matter.reference}` : ''}`}
                />
                <div className="flex gap-2">
                    <Button variant="outline" asChild>
                        <Link href={index()}>All matters</Link>
                    </Button>
                    {can.update && (
                        <Button asChild>
                            <Link href={edit(matter.id)}>Edit</Link>
                        </Button>
                    )}
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Bills</CardTitle>
                        <CardDescription>
                            Bills on this matter, newest first.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        {bills.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                No bills yet.
                            </p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {bills.map((b) => (
                                    <li
                                        key={b.id}
                                        className="flex items-center justify-between py-2"
                                    >
                                        <span>
                                            {b.number ?? 'Draft'}
                                            {b.version > 1 && ` (v${b.version})`}
                                        </span>
                                        <span className="flex items-center gap-3">
                                            <Badge variant="outline">
                                                {b.status}
                                            </Badge>
                                            <span className="tabular-nums">
                                                {formatKes(b.total_cents)}
                                            </span>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
            </div>
        </>
    );
}