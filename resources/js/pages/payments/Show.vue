<script setup lang="ts">
import { Head, Link, setLayoutProps } from '@inertiajs/vue3';
import { ArrowLeft, Printer } from '@lucide/vue';
import StatusPill from '@/components/StatusPill.vue';
import { Button } from '@/components/ui/button';
import { formatCurrency, formatDate, formatDateTime } from '@/lib/format';
import { show as customerShow } from '@/routes/customers';
import { index as vouchersIndex, show as voucherShow } from '@/routes/vouchers';
import { show } from '@/routes/payments';
import type { Payment } from '@/types';

const props = defineProps<{
    payment: Payment;
    methodLabel: string;
}>();

setLayoutProps({
    breadcrumbs: [
        { title: 'Cobros', href: vouchersIndex() },
        { title: props.payment.folio, href: show(props.payment.id) },
    ],
});

const print = () => window.print();
</script>

<template>
    <Head :title="payment.folio" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
        <div
            class="flex flex-wrap items-center justify-between gap-3 print:hidden"
        >
            <Button v-if="payment.customer" variant="ghost" size="sm" as-child>
                <Link :href="customerShow(payment.customer.id)"
                    ><ArrowLeft /> Estado de cuenta</Link
                >
            </Button>
            <Button variant="outline" size="sm" @click="print"
                ><Printer /> Imprimir</Button
            >
        </div>

        <article class="overflow-hidden rounded-xl border bg-card shadow-xs">
            <header
                class="flex flex-col gap-4 border-b p-6 sm:flex-row sm:items-start sm:justify-between"
            >
                <div class="space-y-1">
                    <p
                        class="text-xs font-semibold text-muted-foreground uppercase"
                    >
                        Recibo de pago
                    </p>
                    <h1 class="font-mono text-2xl font-bold tracking-tight">
                        {{ payment.folio }}
                    </h1>
                    <p class="text-sm text-muted-foreground">
                        {{ formatDateTime(payment.paid_at) }} · Recibió
                        {{ payment.user?.name ?? '—' }}
                    </p>
                </div>
                <div class="sm:text-right">
                    <p class="text-xs text-muted-foreground">Monto recibido</p>
                    <p class="text-3xl font-bold text-success tabular">
                        {{ formatCurrency(payment.amount) }}
                    </p>
                    <p class="text-sm text-muted-foreground">
                        {{ methodLabel }}
                        <template v-if="payment.reference">
                            · Ref.
                            <span class="font-mono">{{
                                payment.reference
                            }}</span>
                        </template>
                    </p>
                </div>
            </header>

            <div v-if="payment.customer" class="border-b p-6">
                <p class="text-xs text-muted-foreground">Cliente</p>
                <p class="font-semibold">{{ payment.customer.name }}</p>
                <p
                    v-if="payment.customer.tax_id"
                    class="font-mono text-xs text-muted-foreground"
                >
                    NIT {{ payment.customer.tax_id }}
                </p>
                <p
                    v-if="payment.notes"
                    class="mt-2 text-sm text-muted-foreground"
                >
                    {{ payment.notes }}
                </p>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead
                        class="bg-muted/50 text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        <tr>
                            <th scope="col" class="px-6 py-2.5 text-left">
                                Comprobante aplicado
                            </th>
                            <th scope="col" class="px-3 py-2.5 text-left">
                                Ingreso
                            </th>
                            <th scope="col" class="px-3 py-2.5 text-left">
                                Estado actual
                            </th>
                            <th scope="col" class="px-3 py-2.5 text-right">
                                Saldo actual
                            </th>
                            <th scope="col" class="px-6 py-2.5 text-right">
                                Aplicado
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="a in payment.allocations" :key="a.id">
                            <td class="px-6 py-3">
                                <Link
                                    v-if="a.voucher"
                                    :href="voucherShow(a.voucher.id)"
                                    class="font-mono font-semibold hover:underline"
                                    >{{ a.voucher.folio }}</Link
                                >
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >Emitido
                                    {{ formatDate(a.voucher?.issued_at) }} ·
                                    total
                                    {{ formatCurrency(a.voucher?.total) }}</span
                                >
                            </td>
                            <td class="px-3 py-3 font-mono">
                                {{ a.voucher?.receipt?.folio ?? '—' }}
                            </td>
                            <td class="px-3 py-3">
                                <StatusPill
                                    v-if="a.voucher"
                                    :status="a.voucher.status"
                                />
                            </td>
                            <td class="px-3 py-3 text-right tabular">
                                {{ formatCurrency(a.voucher?.balance) }}
                            </td>
                            <td
                                class="px-6 py-3 text-right font-semibold tabular"
                            >
                                {{ formatCurrency(a.amount) }}
                            </td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr class="border-t bg-muted/30">
                            <td
                                colspan="4"
                                class="px-6 py-3 text-right font-medium"
                            >
                                Total aplicado
                            </td>
                            <td
                                class="px-6 py-3 text-right text-base font-bold tabular"
                            >
                                {{ formatCurrency(payment.amount) }}
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </article>
    </div>
</template>
