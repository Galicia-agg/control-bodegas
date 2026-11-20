<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    ChevronLeft,
    ChevronRight,
    MapPin,
    Phone,
    Route as RouteIcon,
    Truck,
} from '@lucide/vue';
import { computed } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatusPill from '@/components/StatusPill.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { useFilters } from '@/composables/useFilters';
import { routes as routesIndex, show } from '@/routes/deliveries';
import type { Carrier, Delivery } from '@/types';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Rutas', href: routesIndex() }] },
});

type RouteGroup = {
    carrier: Carrier | null;
    stops: Delivery[];
    units: number;
    pending: number;
};

const props = defineProps<{
    routes: RouteGroup[];
    carriers: (Pick<Carrier, 'id' | 'name' | 'vehicle_plate'> & {
        is_active: boolean;
    })[];
    filters: { date: string; carrier: number | null };
}>();

const { filters } = useFilters(
    routesIndex.url(),
    {
        date: props.filters.date,
        carrier: (props.filters.carrier ?? '') as number | '',
    },
    0,
);

const pad = (n: number) => String(n).padStart(2, '0');
const toIso = (d: Date) =>
    `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const parseIso = (iso: string) => {
    const [y, m, d] = iso.split('-').map(Number);

    return new Date(y, m - 1, d);
};

const shiftDay = (days: number) => {
    const d = parseIso(filters.date || toIso(new Date()));
    d.setDate(d.getDate() + days);
    filters.date = toIso(d);
};

const goToday = () => {
    filters.date = toIso(new Date());
};

const isToday = computed(() => filters.date === toIso(new Date()));

const dateLabel = computed(() =>
    new Intl.DateTimeFormat('es-GT', { dateStyle: 'full' }).format(
        parseIso(props.filters.date),
    ),
);

const timeFmt = new Intl.DateTimeFormat('es-GT', { timeStyle: 'short' });
const formatTime = (value: string) => timeFmt.format(new Date(value));

const totalStops = computed(() =>
    props.routes.reduce((sum, r) => sum + r.stops.length, 0),
);
</script>

<template>
    <Head title="Rutas" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Rutas de entrega"
            description="Entregas a domicilio de un día, agrupadas por camión o medio de transporte."
        />

        <div
            class="flex flex-col gap-3 rounded-xl border bg-card p-4 shadow-xs sm:flex-row sm:flex-wrap sm:items-center"
        >
            <div class="flex items-center gap-1">
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    aria-label="Día anterior"
                    @click="shiftDay(-1)"
                >
                    <ChevronLeft />
                </Button>
                <Input
                    v-model="filters.date"
                    type="date"
                    class="w-44"
                    aria-label="Fecha de la ruta"
                    required
                />
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    aria-label="Día siguiente"
                    @click="shiftDay(1)"
                >
                    <ChevronRight />
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    :disabled="isToday"
                    @click="goToday"
                >
                    Hoy
                </Button>
            </div>
            <NativeSelect
                v-model="filters.carrier"
                class="sm:w-64"
                aria-label="Filtrar por transporte"
            >
                <option value="">Todos los transportes</option>
                <option v-for="c in carriers" :key="c.id" :value="c.id">
                    {{ c.name
                    }}{{ c.vehicle_plate ? ` · ${c.vehicle_plate}` : ''
                    }}{{ c.is_active ? '' : ' (inactivo)' }}
                </option>
            </NativeSelect>
            <p
                class="text-sm text-muted-foreground first-letter:uppercase sm:ml-auto"
            >
                {{ dateLabel }} · {{ totalStops }} entrega(s)
            </p>
        </div>

        <EmptyState
            v-if="!routes.length"
            :icon="RouteIcon"
            title="Sin entregas para esta fecha"
            description="No hay entregas a domicilio registradas con los filtros seleccionados."
            class="rounded-xl border bg-card"
        />

        <section
            v-for="route in routes"
            :key="route.carrier?.id ?? 0"
            class="overflow-hidden rounded-xl border bg-card shadow-xs"
        >
            <header
                class="flex flex-wrap items-center justify-between gap-3 border-b bg-muted/40 p-4"
            >
                <div class="flex items-center gap-3">
                    <div
                        class="grid size-10 place-items-center rounded-lg bg-primary/10 text-primary"
                    >
                        <Truck class="size-5" aria-hidden="true" />
                    </div>
                    <div>
                        <h2 class="font-semibold">
                            {{
                                route.carrier?.name ??
                                'Sin transportista asignado'
                            }}
                        </h2>
                        <p
                            v-if="route.carrier"
                            class="text-xs text-muted-foreground"
                        >
                            {{
                                route.carrier.kind === 'propio'
                                    ? 'Flota propia'
                                    : 'Transportista externo'
                            }}
                            <template v-if="route.carrier.vehicle_plate">
                                · Placa
                                <span class="font-mono">{{
                                    route.carrier.vehicle_plate
                                }}</span>
                            </template>
                            <template v-if="route.carrier.driver_name">
                                · Piloto {{ route.carrier.driver_name }}
                            </template>
                            <template v-if="route.carrier.phone">
                                · {{ route.carrier.phone }}
                            </template>
                        </p>
                    </div>
                </div>
                <p class="text-sm text-muted-foreground">
                    <span class="font-semibold text-foreground tabular">{{
                        route.stops.length
                    }}</span>
                    parada(s) ·
                    <span class="tabular">{{ route.units }}</span> unidad(es) ·
                    <span class="tabular">{{ route.pending }}</span>
                    pendiente(s)
                </p>
            </header>

            <ol class="divide-y">
                <li
                    v-for="(stop, i) in route.stops"
                    :key="stop.id"
                    class="flex flex-col gap-2 p-4 sm:flex-row sm:items-start sm:gap-4"
                >
                    <span
                        class="grid size-7 shrink-0 place-items-center rounded-full bg-muted font-mono text-xs font-semibold"
                        >{{ i + 1 }}</span
                    >
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium">
                            <Link
                                :href="show(stop.id)"
                                class="font-mono hover:underline"
                                >{{ stop.folio }}</Link
                            >
                            · {{ stop.receipt.customer.name }}
                            <span
                                class="font-mono text-xs text-muted-foreground"
                                >({{ stop.receipt.folio }})</span
                            >
                        </p>
                        <p
                            class="mt-1 flex items-start gap-1.5 text-sm text-muted-foreground"
                        >
                            <MapPin
                                class="mt-0.5 size-4 shrink-0"
                                aria-hidden="true"
                            />
                            {{ stop.destination_address ?? '—' }}
                        </p>
                        <p
                            class="mt-0.5 flex items-center gap-1.5 text-xs text-muted-foreground"
                        >
                            <Phone class="size-3.5" aria-hidden="true" />
                            {{ stop.destination_phone ?? 'Sin teléfono' }} ·
                            Recibe: {{ stop.recipient_name }} ·
                            {{ stop.units_count }} unidad(es)
                        </p>
                    </div>
                    <div
                        class="flex items-center gap-3 sm:flex-col sm:items-end"
                    >
                        <StatusPill :status="stop.status" />
                        <span class="text-xs text-muted-foreground tabular">{{
                            formatTime(stop.released_at)
                        }}</span>
                    </div>
                </li>
            </ol>
        </section>
    </div>
</template>
