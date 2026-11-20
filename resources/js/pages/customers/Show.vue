<script setup lang="ts">
import { Head, Link, setLayoutProps, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Banknote } from '@lucide/vue';
import { computed } from 'vue';
import FormField from '@/components/FormField.vue';
import ReceiptStatusBadge from '@/components/ReceiptStatusBadge.vue';
import StatusPill from '@/components/StatusPill.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import {
    formatCurrency,
    formatDate,
    formatDateTime,
    formatNumber,
} from '@/lib/format';
import { index, show } from '@/routes/customers';
import { show as paymentShow, store as paymentStore } from '@/routes/payments';
import { show as receiptShow } from '@/routes/receipts';
import { show as voucherShow } from '@/routes/vouchers';
import type { Customer, Payment, ReceiptStatus, VoucherStatus } from '@/types';

type Row = {
    id: number;
    folio: string;
    status: ReceiptStatus;
    received_at: string;
    warehouse: string;
    units_count: number;
    billed: number | null;
    paid: number | null;
    pending: number | null;
    accruing: number | null;
};

type OutstandingVoucher = {
    id: number;
    folio: string;
    total: string;
    paid_amount: string;
    balance: number;
    status: VoucherStatus;
    issued_at: string;
    receipt: { id: number; folio: string };
    delivery: { id: number; folio: string } | null;
};

const props = defineProps<{
    customer: Customer;
    receipts: Row[];
    canSeeMoney: boolean;
    outstanding: OutstandingVoucher[];
    payments: Payment[];
    paymentMethods: { value: string; label: string }[];
    canCollect: boolean;
}>();

setLayoutProps({
    breadcrumbs: [
        { title: 'Clientes', href: index() },
        { title: props.customer.name, href: show(props.customer.id) },
    ],
});

const sum = (key: 'billed' | 'paid' | 'pending' | 'accruing') =>
    props.receipts.reduce((total, r) => total + Number(r[key] ?? 0), 0);

const totalOwed = computed(() =>
    props.outstanding.reduce((total, v) => total + v.balance, 0),
);

const form = useForm({
    amount: '',
    payment_method: props.paymentMethods[0]?.value ?? 'efectivo',
    payment_reference: '',
    notes: '',
});

const submit = () =>
    form.post(paymentStore.url(props.customer.id), { preserveScroll: true });

// Same rule as the server: oldest vouchers first, in cents to avoid rounding.
const preview = computed(() => {
    let remaining = Math.round(Number(form.amount || 0) * 100);
    const applied = new Map<number, number>();

    for (const v of props.outstanding) {
        if (remaining <= 0) {
            break;
        }

        const take = Math.min(remaining, Math.round(v.balance * 100));
        applied.set(v.id, take / 100);
        remaining -= take;
    }

    return { applied, excess: remaining / 100 };
});

const methodLabel = (value: string) =>
    props.paymentMethods.find((m) => m.value === value)?.label ?? value;
</script>

<template>
    <Head :title="customer.name" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
        <div class="flex items-center justify-between print:hidden">
            <Button variant="ghost" size="sm" as-child>
                <Link :href="index()"><ArrowLeft /> Volver</Link>
            </Button>
        </div>

        <header class="space-y-1">
            <h1 class="text-2xl font-bold tracking-tight">
                {{ customer.name }}
            </h1>
            <p class="text-sm text-muted-foreground">
                <span v-if="customer.tax_id" class="font-mono"
                    >NIT {{ customer.tax_id }}</span
                >
                <template v-if="customer.contact_name">
                    · {{ customer.contact_name }}
                </template>
                <template v-if="customer.phone">
                    · {{ customer.phone }}
                </template>
            </p>
        </header>

        <section
            v-if="canSeeMoney"
            class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4"
            aria-label="Resumen de cuenta"
        >
            <div class="rounded-xl border bg-card p-5 shadow-xs">
                <p class="text-sm text-muted-foreground">Facturado</p>
                <p class="text-2xl font-bold tabular">
                    {{ formatCurrency(sum('billed')) }}
                </p>
            </div>
            <div class="rounded-xl border bg-card p-5 shadow-xs">
                <p class="text-sm text-muted-foreground">Cobrado</p>
                <p class="text-2xl font-bold text-success tabular">
                    {{ formatCurrency(sum('paid')) }}
                </p>
            </div>
            <div class="rounded-xl border bg-card p-5 shadow-xs">
                <p class="text-sm text-muted-foreground">Pendiente de pago</p>
                <p class="text-2xl font-bold tabular">
                    {{ formatCurrency(sum('pending')) }}
                </p>
            </div>
            <div class="rounded-xl border bg-card p-5 shadow-xs">
                <p class="text-sm text-muted-foreground">
                    Almacenaje acumulado sin cobrar
                </p>
                <p class="text-2xl font-bold tabular">
                    {{ formatCurrency(sum('accruing')) }}
                </p>
                <p class="text-xs text-muted-foreground">
                    De la mercadería aún en bodega, a hoy.
                </p>
            </div>
        </section>

        <section
            v-if="canSeeMoney"
            class="overflow-hidden rounded-xl border bg-card shadow-xs"
        >
            <header
                class="flex flex-wrap items-center justify-between gap-2 border-b px-5 py-3"
            >
                <div>
                    <h2 class="font-semibold">Cuentas por cobrar</h2>
                    <p class="text-xs text-muted-foreground">
                        Un pago se aplica a los comprobantes más antiguos
                        primero.
                    </p>
                </div>
                <p class="text-sm">
                    Saldo total:
                    <span class="font-bold tabular">{{
                        formatCurrency(totalOwed)
                    }}</span>
                </p>
            </header>

            <div v-if="outstanding.length" class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead
                        class="bg-muted/50 text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        <tr>
                            <th class="px-5 py-2.5 text-left">Comprobante</th>
                            <th class="px-3 py-2.5 text-left">Ingreso</th>
                            <th class="px-3 py-2.5 text-left">Estado</th>
                            <th class="px-3 py-2.5 text-right">Total</th>
                            <th class="px-3 py-2.5 text-right">Pagado</th>
                            <th class="px-3 py-2.5 text-right">Saldo</th>
                            <th
                                v-if="canCollect && Number(form.amount) > 0"
                                class="px-5 py-2.5 text-right"
                            >
                                Se aplicará
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="v in outstanding" :key="v.id">
                            <td class="px-5 py-3">
                                <Link
                                    :href="voucherShow(v.id)"
                                    class="font-mono font-semibold hover:underline"
                                    >{{ v.folio }}</Link
                                >
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >{{ formatDate(v.issued_at) }}</span
                                >
                            </td>
                            <td class="px-3 py-3 font-mono">
                                {{ v.receipt.folio }}
                            </td>
                            <td class="px-3 py-3">
                                <StatusPill :status="v.status" />
                            </td>
                            <td class="px-3 py-3 text-right tabular">
                                {{ formatCurrency(v.total) }}
                            </td>
                            <td class="px-3 py-3 text-right tabular">
                                {{ formatCurrency(v.paid_amount) }}
                            </td>
                            <td
                                class="px-3 py-3 text-right font-medium tabular"
                            >
                                {{ formatCurrency(v.balance) }}
                            </td>
                            <td
                                v-if="canCollect && Number(form.amount) > 0"
                                class="px-5 py-3 text-right font-semibold text-success tabular"
                            >
                                {{
                                    preview.applied.has(v.id)
                                        ? formatCurrency(
                                              preview.applied.get(v.id),
                                          )
                                        : '—'
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p
                v-else
                class="px-5 py-6 text-center text-sm text-muted-foreground"
            >
                El cliente no tiene saldos pendientes.
            </p>

            <form
                v-if="canCollect && outstanding.length"
                class="grid gap-4 border-t bg-muted/20 p-5 sm:grid-cols-2 xl:grid-cols-4 print:hidden"
                @submit.prevent="submit"
            >
                <FormField
                    label="Monto recibido (Q)"
                    for="amount"
                    :error="form.errors.amount"
                    :hint="
                        preview.excess > 0
                            ? `Excede el saldo por ${formatCurrency(preview.excess)}.`
                            : 'Se rebaja automáticamente de lo pendiente.'
                    "
                >
                    <Input
                        id="amount"
                        v-model="form.amount"
                        type="number"
                        min="0.01"
                        :max="totalOwed"
                        step="0.01"
                        inputmode="decimal"
                        required
                    />
                </FormField>
                <FormField
                    label="Forma de pago"
                    for="payment_method"
                    :error="form.errors.payment_method"
                >
                    <NativeSelect
                        id="payment_method"
                        v-model="form.payment_method"
                    >
                        <option
                            v-for="m in paymentMethods"
                            :key="m.value"
                            :value="m.value"
                        >
                            {{ m.label }}
                        </option>
                    </NativeSelect>
                </FormField>
                <FormField
                    label="Referencia"
                    for="payment_reference"
                    :error="form.errors.payment_reference"
                    hint="Boleta, cheque o transferencia."
                >
                    <Input
                        id="payment_reference"
                        v-model="form.payment_reference"
                    />
                </FormField>
                <div class="flex items-end">
                    <Button
                        type="submit"
                        class="w-full"
                        :disabled="
                            form.processing ||
                            !(Number(form.amount) > 0) ||
                            preview.excess > 0
                        "
                    >
                        <Spinner v-if="form.processing" /><Banknote v-else />
                        Registrar pago
                    </Button>
                </div>
            </form>
        </section>

        <section
            v-if="canSeeMoney && payments.length"
            class="overflow-hidden rounded-xl border bg-card shadow-xs"
        >
            <h2 class="border-b px-5 py-3 font-semibold">Pagos recibidos</h2>
            <ul class="divide-y text-sm">
                <li
                    v-for="p in payments"
                    :key="p.id"
                    class="flex flex-wrap items-center justify-between gap-2 px-5 py-3"
                >
                    <div>
                        <Link
                            :href="paymentShow(p.id)"
                            class="font-mono font-semibold hover:underline"
                            >{{ p.folio }}</Link
                        >
                        <span class="text-muted-foreground">
                            · {{ methodLabel(p.method) }}
                            <template v-if="p.reference">
                                · Ref. {{ p.reference }}
                            </template>
                        </span>
                        <p class="text-xs text-muted-foreground">
                            {{ formatDateTime(p.paid_at) }} · Aplicado a
                            {{
                                (p.allocations ?? [])
                                    .map((a) => a.voucher?.folio)
                                    .join(', ')
                            }}
                        </p>
                    </div>
                    <span class="font-semibold text-success tabular">{{
                        formatCurrency(p.amount)
                    }}</span>
                </li>
            </ul>
        </section>

        <div class="overflow-hidden rounded-xl border bg-card shadow-xs">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead
                        class="bg-muted/50 text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        <tr>
                            <th class="px-6 py-2.5 text-left">Ingreso</th>
                            <th class="px-3 py-2.5 text-left">Estado</th>
                            <th class="px-3 py-2.5 text-left">Bodega</th>
                            <th class="px-3 py-2.5 text-right">Unidades</th>
                            <template v-if="canSeeMoney">
                                <th class="px-3 py-2.5 text-right">
                                    Facturado
                                </th>
                                <th class="px-3 py-2.5 text-right">Cobrado</th>
                                <th class="px-3 py-2.5 text-right">
                                    Pendiente
                                </th>
                                <th class="px-6 py-2.5 text-right">
                                    Acumulando
                                </th>
                            </template>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="r in receipts" :key="r.id">
                            <td class="px-6 py-3">
                                <Link
                                    :href="receiptShow(r.id)"
                                    class="font-mono font-semibold hover:underline"
                                    >{{ r.folio }}</Link
                                >
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >{{ formatDate(r.received_at) }}</span
                                >
                            </td>
                            <td class="px-3 py-3">
                                <ReceiptStatusBadge :status="r.status" />
                            </td>
                            <td class="px-3 py-3">{{ r.warehouse }}</td>
                            <td class="px-3 py-3 text-right tabular">
                                {{ formatNumber(r.units_count) }}
                            </td>
                            <template v-if="canSeeMoney">
                                <td class="px-3 py-3 text-right tabular">
                                    {{ formatCurrency(r.billed) }}
                                </td>
                                <td class="px-3 py-3 text-right tabular">
                                    {{ formatCurrency(r.paid) }}
                                </td>
                                <td class="px-3 py-3 text-right tabular">
                                    {{ formatCurrency(r.pending) }}
                                </td>
                                <td class="px-6 py-3 text-right tabular">
                                    {{ formatCurrency(r.accruing) }}
                                </td>
                            </template>
                        </tr>
                        <tr v-if="!receipts.length">
                            <td
                                colspan="8"
                                class="px-6 py-8 text-center text-muted-foreground"
                            >
                                Este cliente aún no tiene ingresos.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>
