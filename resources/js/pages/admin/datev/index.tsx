import { Form, Head, Link, usePage } from '@inertiajs/react';
import DatevExportController from '@/actions/App/Http/Controllers/Admin/DatevExportController';
import { Field } from '@/components/shop/field';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTrans } from '@/hooks/use-translation';
import { index } from '@/routes/admin/datev';
import { edit as shopSettings } from '@/routes/admin/settings';

type Props = {
    exports: {
        id: number;
        from_date: string;
        to_date: string;
        invoice_count: number;
        booking_count: number;
        sha256: string;
        user: string | null;
        created_at: string | null;
        replaced: boolean;
    }[];
    unexported_count: number;
    problems: string[];
    defaults: { from: string; to: string };
};

export default function DatevIndex({
    exports,
    unexported_count,
    problems,
    defaults,
}: Props) {
    const { t } = useTrans();
    const canEditSettings = usePage<{
        auth: { user: { areas: string[] } };
    }>().props.auth.user.areas.includes('settings');

    return (
        <>
            <Head title={t('DATEV export')} />

            <div className="max-w-4xl space-y-6 p-4">
                <Card>
                    <CardHeader>
                        <CardTitle>{t('New export')}</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <p className="text-sm text-muted-foreground">
                            {t(
                                ':count documents not exported yet. Each invoice and credit note is exported once (EXTF Buchungsstapel).',
                                { count: unexported_count },
                            )}
                        </p>
                        {problems.length > 0 && (
                            <div className="text-sm text-destructive">
                                <p>
                                    {t(
                                        'Nothing can be exported until this is corrected in the shop settings:',
                                    )}
                                </p>
                                <ul className="list-disc pl-5">
                                    {problems.map((problem) => (
                                        <li key={problem}>{problem}</li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        <Form
                            {...DatevExportController.store.form()}
                            className="flex flex-wrap items-start gap-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <Field
                                        label={t('From')}
                                        name="from"
                                        type="date"
                                        required
                                        defaultValue={defaults.from}
                                        error={errors.from}
                                    />
                                    <Field
                                        label={t('To')}
                                        name="to"
                                        type="date"
                                        required
                                        defaultValue={defaults.to}
                                        error={errors.to}
                                    />
                                    <Button
                                        disabled={
                                            processing || problems.length > 0
                                        }
                                        className="mt-5"
                                    >
                                        {t('Export')}
                                    </Button>
                                    <div className="w-full space-y-1 text-sm">
                                        <label className="flex items-center gap-2">
                                            <input
                                                type="checkbox"
                                                name="include_exported"
                                                value="1"
                                                aria-describedby="include-exported-help"
                                                className="size-4"
                                            />
                                            {t(
                                                'Export documents again that are already in an export',
                                            )}
                                        </label>
                                        <p
                                            id="include-exported-help"
                                            className="text-xs text-muted-foreground"
                                        >
                                            {t(
                                                'Only when the earlier file was not imported into DATEV: otherwise the bookings are there twice.',
                                            )}
                                        </p>
                                    </div>
                                </>
                            )}
                        </Form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Exports')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        {exports.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('No exports yet.')}
                            </p>
                        ) : (
                            <table className="w-full text-sm">
                                <thead className="text-left text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2 font-medium">
                                            {t('Period')}
                                        </th>
                                        <th className="px-3 py-2 text-right font-medium">
                                            {t('Documents')}
                                        </th>
                                        <th className="px-3 py-2 text-right font-medium">
                                            {t('Bookings')}
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            {t('Created')}
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            SHA-256
                                        </th>
                                        <th className="px-3 py-2 font-medium" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {exports.map((row) => (
                                        <tr key={row.id} className="border-t">
                                            <td className="px-3 py-2">
                                                {row.from_date} – {row.to_date}
                                                {row.replaced && (
                                                    <Badge
                                                        variant="outline"
                                                        className="ml-2"
                                                    >
                                                        {t('replaced')}
                                                    </Badge>
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-right">
                                                {row.invoice_count}
                                            </td>
                                            <td className="px-3 py-2 text-right">
                                                {row.booking_count}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.created_at}
                                                {row.user && ` · ${row.user}`}
                                            </td>
                                            <td
                                                className="px-3 py-2 font-mono text-xs"
                                                title={row.sha256}
                                            >
                                                {row.sha256.slice(0, 12)}…
                                            </td>
                                            <td className="px-3 py-2 text-right">
                                                <a
                                                    href={DatevExportController.download.url(
                                                        row.id,
                                                    )}
                                                    className="underline underline-offset-4"
                                                >
                                                    CSV
                                                </a>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </CardContent>
                </Card>

                <p className="text-sm text-muted-foreground">
                    {t(
                        'Consultant number, client number and accounts are set under Shop settings, DATEV export.',
                    )}{' '}
                    {canEditSettings && (
                        <Link
                            href={shopSettings()}
                            className="underline underline-offset-4"
                        >
                            {t('Shop settings')}
                        </Link>
                    )}
                </p>
            </div>
        </>
    );
}

DatevIndex.layout = {
    breadcrumbs: [{ title: 'DATEV export', href: index() }],
};
