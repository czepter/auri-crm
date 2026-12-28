<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from "vue";
import { Link, router, usePage } from "@inertiajs/vue3";
import { useMediaQuery } from "@vueuse/core";
import { toast } from "vue-sonner";
import { Check } from "lucide-vue-next";
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from "@/ui/dropdown-menu";
import { Toaster } from "@/ui/sonner";
import { SkeletonSwap } from "@/ui/skeleton-swap";
import CommandPalette from "@/admin/layouts/CommandPalette.vue";
import StudioLogo from "@/admin/components/StudioLogo.vue";
import { Alert } from "@/ui/alert";
import { Button } from "@/ui/button";
import { navItems, phoneNav, studioKeys } from "@/admin/lib/nav";
import { useTheme, type ThemeMode } from "@/admin/lib/theme";
import { Dialog, DialogContent, DialogTitle } from "@/ui/dialog";

const props = defineProps<{ active: string }>();

const palette = ref<InstanceType<typeof CommandPalette> | null>(null);

// Only a full navigation to a list: a form post or a partial reload keeps the
// page it is on, and a detail screen has no list shape to stand in for.
const LISTS = /^\/(anfragen|projekte|kontakte|galerien|rechnungen|angebote|aufgaben)\/?$/;
const loading = ref(false);
onMounted(() => {
    const offStart = router.on("start", ({ detail }) => {
        loading.value = !detail.visit.async && detail.visit.method === "get" && LISTS.test(detail.visit.url.pathname);
    });
    const offFinish = router.on("finish", () => (loading.value = false));

    onUnmounted(() => {
        offStart();
        offFinish();
    });
});

const page = usePage();

// The server's own flash (session()->flash('status', ...)) survives exactly
// one request — watch instead of reading it once, so a redirect that sets it
// after this layout has already mounted still surfaces it. Only once mounted:
// a toast fired before <Toaster> subscribes is dropped.
onMounted(() =>
    watch(
        () => page.props.flash?.status,
        (status) => {
            if (status) toast.success(status);
        },
        { immediate: true },
    ),
);

const user = computed(() => page.props.auth.user);

watch(
    () => user.value?.textSize,
    (size) => {
        if (size) document.documentElement.dataset.textSize = size;
    },
);
const nav = computed(() => page.props.nav);
const release = computed(() => page.props.release);

// Initials, since users carries no avatar column — the same fallback the crew
// stack uses, for the same reason.
const initials = computed(() => {
    const words = (user.value?.name ?? "").trim().split(/\s+/).filter(Boolean);
    const picked =
        words.length > 1 ? [words[0], words[words.length - 1]] : words;

    return picked
        .map((word) => word[0])
        .join("")
        .toUpperCase();
});

const can = computed(() => page.props.auth.can ?? []);

// Die Zeilen selbst stehen in lib/nav.ts, damit die Befugnisregel ohne
// gemountete Komponente pruefbar ist.
const items = computed(() => navItems(can.value, nav.value ?? {}));

const phone = computed(() => phoneNav(items.value));
const studioRows = computed(() => items.value.filter((item) => item.studio));
const studioIcon =
    '<rect x="4" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.5"/>';
const moreOpen = ref(false);
const phoneViewport = useMediaQuery("(max-width: 640px)");
const { mode: themeMode, setMode: setThemeMode } = useTheme();
const themeOptions: { value: ThemeMode; labelKey: string }[] = [
    { value: "light", labelKey: "nav.themeLight" },
    { value: "dark", labelKey: "nav.themeDark" },
    { value: "system", labelKey: "nav.themeSystem" },
];

function search() {
    moreOpen.value = false;
    nextTick(() => palette.value?.open());
}

// Die Aufklapper ohne gespeicherten Zustand: wer in einem Zweig steht,
// sieht ihn offen, und beim Verlassen faellt er wieder zu. Das ist der Zustand,
// den man ohnehin will, und spart den Speicher dafuer.
const studioOpen = ref(studioKeys.includes(props.active));
const collectorsOpen = ref<Record<string, boolean>>(
    Object.fromEntries(
        items.value.flatMap((item) =>
            item.children
                ? [[item.key, item.children.some((child) => child.key === props.active)]]
                : [],
        ),
    ),
);
</script>

<template>
    <div class="flex min-h-screen max-[640px]:flex-col">
        <a class="skip-link" href="#inhalt">{{ $t("common.skipToContent") }}</a>
        <!-- The marker alone, no value: the palette is on :root since crm.css
         stopped scoping it. What is left for the attribute to do is take the
         nav out of tokens.css's unlayered svg reset, which no utility can
         outrank. -->
        <aside data-tokens class="flex-none">
            <nav
                :aria-label="$t('nav.main')"
                class="sticky top-0 flex h-screen w-60 flex-col overflow-y-auto border-r-0 px-3 py-4 max-[1132px]:w-14 max-[1132px]:px-2 max-[640px]:hidden"
            >
                <div class="mb-4 flex items-start gap-1 max-[1132px]:justify-center">
                    <Link
                        class="flex min-w-0 flex-1 flex-col gap-2 rounded-[var(--r)] px-2 py-1 text-body font-semibold text-foreground no-underline transition-colors duration-[120ms] ease-out hover:bg-sunk max-[1132px]:flex-none max-[1132px]:items-center max-[1132px]:px-0"
                        href="/"
                        :title="$page.props.brand"
                    >
                        <StudioLogo :name="$page.props.brand" :logo-url="$page.props.brandLogo" />
                        <span class="max-[1132px]:sr-only">{{ $page.props.brand }}</span>
                    </Link>
                    <Link
                        v-if="can.includes('manage_leads')"
                        class="mt-1 flex size-8 flex-none items-center justify-center rounded-[var(--r)] text-ink-2 no-underline transition-colors duration-[120ms] ease-out hover:bg-sunk hover:text-foreground max-[1132px]:hidden"
                        href="/anfragen/neu"
                        :title="$t('leads.createKicker')"
                        :aria-label="$t('leads.createKicker')"
                    >
                        <svg class="size-4.25 fill-none stroke-current stroke-[1.6] [stroke-linecap:round]" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14" /></svg>
                    </Link>
                </div>

                <!-- Above the navigation, not in it: it does not change page, it
             opens a tool. The shortcut stands where a count would. -->
                <button
                    class="mb-4 flex min-h-10 w-full cursor-pointer items-center gap-2 rounded-[var(--r)] border border-control bg-background px-3 py-2 text-left text-body text-ink-2 transition-colors duration-[120ms] ease-out hover:bg-sunk max-[1132px]:justify-center max-[1132px]:border-0 max-[1132px]:bg-sunk max-[1132px]:px-0 max-[1132px]:py-2"
                    type="button"
                    @click="palette?.open()"
                >
                    <svg
                        class="size-4.25 flex-none fill-none stroke-ink-2 stroke-[1.6] [stroke-linecap:round]"
                        viewBox="0 0 24 24"
                    >
                        <circle cx="11" cy="11" r="6.5" />
                        <path d="m16 16 4.5 4.5" />
                    </svg>
                    <span class="max-[1132px]:sr-only">{{ $t("palette.search") }}</span>
                    <!-- font-sans against the browser's monospace default for kbd; the
               shorthand in crm.css carried the family along. -->
                    <kbd
                        class="ml-auto font-sans text-small  font-semibold tabular-nums text-ink-2 max-[1132px]:hidden"
                        >⌘K</kbd
                    >
                </button>

                <template v-for="item in items" :key="item.key ?? item.group">
                    <template v-if="item.group">
                        <div class="h-4.5" />
                        <!-- Foldable only where a heading is drawn: the narrow rail
                   has none, and without one there would be no handle to open
                   the rows again. -->
                        <button
                            v-if="item.fold"
                            class="flex w-full cursor-pointer items-center border-0 bg-transparent px-2 pb-2 text-left text-small font-semibold text-ink-2 transition-colors duration-[120ms] ease-out hover:text-foreground max-[1132px]:hidden"
                            type="button"
                            :aria-expanded="studioOpen"
                            @click="studioOpen = !studioOpen"
                        >
                            {{ item.group }}
                            <svg
                                class="ml-auto size-3.5 flex-none fill-none stroke-ink-2 stroke-[1.8] [stroke-linecap:round] [stroke-linejoin:round] transition-transform duration-[120ms] ease-out"
                                :class="studioOpen && 'rotate-180'"
                                viewBox="0 0 24 24"
                            >
                                <path d="m6 9 6 6 6-6" />
                            </svg>
                        </button>
                        <div
                            v-else
                            class="px-2 pb-2 text-small font-semibold text-ink-2 max-[1132px]:hidden"
                        >
                            {{ item.group }}
                        </div>
                        <DropdownMenu v-if="item.fold">
                            <DropdownMenuTrigger
                                class="mb-px hidden w-full cursor-pointer items-center justify-center rounded-lg border-0 bg-transparent py-2 transition-colors duration-[120ms] ease-out hover:bg-sunk data-[state=open]:bg-sunk max-[1132px]:flex"
                                :class="studioKeys.includes(props.active) && 'bg-sunk'"
                                :aria-label="item.group"
                                :title="item.group"
                            >
                                <svg
                                    class="size-4.25 flex-none fill-none stroke-[1.6] [stroke-linecap:round] [stroke-linejoin:round]"
                                    :class="studioKeys.includes(props.active) ? 'stroke-ring' : 'stroke-ink-2'"
                                    viewBox="0 0 24 24"
                                    v-html="studioIcon"
                                />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent side="right" align="start" class="w-[190px]">
                                <DropdownMenuItem v-for="row in studioRows" :key="row.key" as-child>
                                    <Link :href="row.href!" :class="row.key === props.active && 'font-semibold'">
                                        <svg
                                            class="size-4.25 flex-none fill-none stroke-ink-2 stroke-[1.6] [stroke-linecap:round] [stroke-linejoin:round]"
                                            viewBox="0 0 24 24"
                                            v-html="row.icon"
                                        />
                                        {{ row.label }}
                                    </Link>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </template>

                    <!-- A collecting entry goes nowhere itself, it opens its rows.
               On the narrow rail it is one icon that opens them as a menu. -->
                    <template v-else-if="item.children">
                        <button
                            class="mb-px flex w-full cursor-pointer items-center gap-2 rounded-lg border-0 bg-transparent px-2 py-2 text-left text-body  text-foreground transition-colors duration-[120ms] ease-out hover:bg-sunk max-[1132px]:hidden"
                            type="button"
                            :aria-expanded="collectorsOpen[item.key!]"
                            @click="collectorsOpen[item.key!] = !collectorsOpen[item.key!]"
                        >
                            <svg
                                class="size-4.25 flex-none fill-none stroke-[1.6] [stroke-linecap:round] [stroke-linejoin:round]"
                                :class="
                                    collectorsOpen[item.key!]
                                        ? 'stroke-foreground'
                                        : 'stroke-ink-2'
                                "
                                viewBox="0 0 24 24"
                                v-html="item.icon"
                            />
                            <span>{{ item.label }}</span>
                            <svg
                                class="ml-auto size-3.5 flex-none fill-none stroke-ink-2 stroke-[1.8] [stroke-linecap:round] [stroke-linejoin:round] transition-transform duration-[120ms] ease-out"
                                :class="collectorsOpen[item.key!] && 'rotate-180'"
                                viewBox="0 0 24 24"
                            >
                                <path d="m6 9 6 6 6-6" />
                            </svg>
                        </button>
                        <DropdownMenu>
                            <DropdownMenuTrigger
                                class="mb-px hidden w-full cursor-pointer items-center justify-center rounded-lg border-0 bg-transparent py-2 transition-colors duration-[120ms] ease-out hover:bg-sunk data-[state=open]:bg-sunk max-[1132px]:flex"
                                :class="item.children.some((child) => child.key === props.active) && 'bg-sunk'"
                                :aria-label="item.label"
                                :title="item.label"
                            >
                                <svg
                                    class="size-4.25 flex-none fill-none stroke-[1.6] [stroke-linecap:round] [stroke-linejoin:round]"
                                    :class="item.children.some((child) => child.key === props.active) ? 'stroke-ring' : 'stroke-ink-2'"
                                    viewBox="0 0 24 24"
                                    v-html="item.icon"
                                />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent side="right" align="start" class="w-[190px]">
                                <DropdownMenuItem v-for="child in item.children" :key="child.key" as-child>
                                    <Link :href="child.href!" :class="child.key === props.active && 'font-semibold'">
                                        <svg
                                            class="size-4.25 flex-none fill-none stroke-ink-2 stroke-[1.6] [stroke-linecap:round] [stroke-linejoin:round]"
                                            viewBox="0 0 24 24"
                                            v-html="child.icon"
                                        />
                                        {{ child.label }}
                                    </Link>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                        <div
                            class="mb-px ml-4 pl-2 max-[1132px]:hidden"
                            :class="!collectorsOpen[item.key!] && 'hidden'"
                        >
                            <Link
                                v-for="child in item.children"
                                :key="child.key"
                                class="mb-px flex items-center gap-2 rounded-lg px-2 py-1 text-body  text-ink-2 no-underline transition-colors duration-[120ms] ease-out hover:bg-sunk hover:text-foreground"
                                :class="child.key === props.active && 'font-semibold text-foreground'"
                                :href="child.href!"
                            >
                                {{ child.label }}
                            </Link>
                        </div>
                    </template>

                    <!-- The label rides in its own span so the narrow breakpoint can
               drop it: ten truncated words are harder to hit than ten icons.
               Studio drops out entirely on a phone — nobody sets up a studio
               from one. -->
                    <Link
                        v-else
                        class="mb-px flex items-center gap-2 rounded-lg px-2 py-2 text-body  text-foreground no-underline transition-colors duration-[120ms] ease-out hover:bg-sunk max-[1132px]:justify-center max-[1132px]:px-0 max-[1132px]:py-2"
                        :class="[
                            item.key === props.active && 'bg-sunk font-semibold',
                            item.studio &&
                                (studioOpen ? 'max-[1132px]:hidden' : 'hidden'),
                        ]"
                        :href="item.href!"
                        :aria-current="item.key === props.active ? 'page' : undefined"
                        :aria-label="item.label"
                        :title="item.label"
                    >
                        <svg
                            class="size-4.25 flex-none fill-none stroke-[1.6] [stroke-linecap:round] [stroke-linejoin:round]"
                            :class="
                                item.key === props.active
                                    ? 'stroke-ring'
                                    : 'stroke-ink-2'
                            "
                            viewBox="0 0 24 24"
                            v-html="item.icon"
                        />
                        <span class="max-[1132px]:sr-only">{{
                            item.label
                        }}</span>
                        <span
                            v-if="item.count !== undefined"
                            class="ml-auto flex-none text-small tabular-nums text-ink-2 max-[1132px]:hidden"
                        >
                            {{ item.count }}
                        </span>
                    </Link>
                </template>

                <!-- Die laufende Version, und der Punkt daneben, wenn
             release-log eine hoehere kennt. Sie ist zugleich der Weg zu den
             Neuigkeiten: ein eigener Nav-Eintrag stand neben
             "Benachrichtigungen" und hiess im Deutschen fast dasselbe.
             mt-auto sitzt hier statt am Konto darunter, damit beide zusammen
             am Fuss der Leiste stehen. -->
                <div class="mt-auto mb-2 flex items-center gap-1 max-[1132px]:hidden">
                    <Link
                        v-if="release"
                        class="flex items-center gap-2 rounded-lg px-2 py-2 text-body  tabular-nums text-ink-2 no-underline transition-colors duration-[120ms] ease-out hover:bg-sunk hover:text-foreground"
                        :class="props.active === 'neuigkeiten' && 'font-semibold text-foreground'"
                        href="/neuigkeiten"
                    >
                        v{{ release.installed }}
                        <span
                            v-if="release.updateAvailable"
                            class="size-1.5 flex-none rounded-full bg-due"
                            :title="$t('releases.available')"
                        />
                    </Link>
                </div>

                <!-- The effective style here is the cascade of both sheets: crm.css
             set the box and the size, tokens.css the weight and the flex
             centring inside the avatar. -->
                <DropdownMenu>
                    <DropdownMenuTrigger
                        class="flex w-full cursor-pointer items-center gap-2 rounded-lg border-0 bg-transparent p-2 text-left text-body  font-semibold text-foreground transition-colors duration-[120ms] ease-out hover:bg-sunk data-[state=open]:bg-sunk max-[1132px]:mt-auto max-[1132px]:justify-center max-[1132px]:p-2"
                        :aria-label="user?.name"
                        :title="user?.name"
                    >
                        <span
                            class="flex size-6 flex-none items-center justify-center rounded-full bg-sunk text-small font-semibold text-ink-2"
                        >
                            {{ initials }}
                        </span>
                        <span class="min-w-0 truncate max-[1132px]:hidden">{{ user?.name }}</span>
                        <svg
                            class="ml-auto size-4 flex-none max-[1132px]:hidden fill-none stroke-ink-2 stroke-[1.75] [stroke-linecap:round] [stroke-linejoin:round]"
                            viewBox="0 0 24 24"
                        >
                            <path d="m8 10 4-4 4 4M8 14l4 4 4-4" />
                        </svg>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent side="top" align="start" class="w-[208px]">
                        <DropdownMenuItem as-child>
                            <Link href="/profil">{{ $t("profile.nav") }}</Link>
                        </DropdownMenuItem>
                        <div class="my-1 h-px bg-border" />
                        <div class="px-2 py-1 text-small font-semibold text-muted-foreground">
                            {{ $t("nav.theme") }}
                        </div>
                        <DropdownMenuItem
                            v-for="option in themeOptions"
                            :key="option.value"
                            @select="setThemeMode(option.value)"
                        >
                            <span>{{ $t(option.labelKey) }}</span>
                            <Check
                                v-if="themeMode === option.value"
                                class="ml-auto size-4"
                                aria-hidden="true"
                            />
                        </DropdownMenuItem>
                        <div class="my-1 h-px bg-border" />
                        <DropdownMenuItem @select="router.post('/logout')">
                            {{ $t("common.signOut") }}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </nav>

            <CommandPalette ref="palette" />
        </aside>

        <header class="hidden items-center justify-between pl-4 pr-2 pt-2 max-[640px]:flex">
            <Link class="inline-flex min-h-11 items-center gap-2 text-body font-semibold text-foreground no-underline" href="/">
                <StudioLogo size="sm" :name="$page.props.brand" :logo-url="$page.props.brandLogo" />
                <span>{{ $page.props.brand }}</span>
            </Link>
            <Link
                v-if="can.includes('manage_leads')"
                class="flex size-11 items-center justify-center rounded-lg text-ink-2 no-underline"
                href="/anfragen/neu"
                :title="$t('leads.createKicker')"
                :aria-label="$t('leads.createKicker')"
            >
                <svg class="size-5 fill-none stroke-current stroke-[1.6] [stroke-linecap:round]" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14" /></svg>
            </Link>
        </header>

        <main id="inhalt" tabindex="-1" class="relative flex min-w-0 flex-1 flex-col outline-none pl-12 max-[640px]:pb-12 max-[640px]:pl-0">
            <Alert
                v-if="page.props.studioDeletion"
                variant="destructive"
                class="mt-4 mr-8 max-[640px]:mr-4"
            >
                {{ $t("settings.deletionOn", { date: page.props.studioDeletion }) }}
                <Button
                    v-if="user?.role === 'admin'"
                    class="ml-auto"
                    variant="outline"
                    type="button"
                    @click="router.delete('/einstellungen/studio-loeschen', { preserveScroll: true })"
                >
                    {{ $t("common.cancel") }}
                </Button>
            </Alert>
            <slot />
            <SkeletonSwap :loading="loading" />
        </main>

        <nav
            :aria-label="$t('nav.phone')"
            class="fixed inset-x-0 bottom-0 z-30 hidden h-[calc(3.5rem+env(safe-area-inset-bottom))] bg-paper pb-[env(safe-area-inset-bottom)] border-t border-rule max-[640px]:flex"
            data-tokens
        >
            <Link
                v-for="item in phone.bar"
                :key="item.key"
                class="relative flex min-h-12 min-w-16 flex-1 flex-col items-center justify-center gap-1 text-small  text-ink-2 no-underline"
                :class="item.key === props.active && 'font-semibold text-foreground'"
                :href="item.href!"
            >
                <svg
                    class="size-4.25 flex-none fill-none stroke-current stroke-[1.6] [stroke-linecap:round] [stroke-linejoin:round]"
                    viewBox="0 0 24 24"
                    v-html="item.icon"
                />
                {{ item.label }}
                <span
                    v-if="item.count"
                    class="absolute top-1 left-1/2 ml-2 grid h-4 min-w-4 place-items-center rounded-full bg-foreground px-1 text-small  text-background"
                >
                    {{ item.count }}
                </span>
            </Link>
            <button
                class="flex min-h-12 min-w-16 flex-1 cursor-pointer flex-col items-center justify-center gap-1 border-0 bg-transparent text-small  text-ink-2"
                type="button"
                @click="moreOpen = true"
            >
                <svg class="size-4.25 flex-none fill-none stroke-current stroke-[1.6] [stroke-linecap:round]" viewBox="0 0 24 24">
                    <path d="M4 7h16M4 12h16M4 17h16" />
                </svg>
                {{ $t("nav.more") }}
            </button>
        </nav>

        <Dialog v-model:open="moreOpen">
            <DialogContent
                hide-close
                class="max-[640px]:top-auto max-[640px]:bottom-0 max-[640px]:left-0 max-[640px]:w-full max-[640px]:max-w-none max-[640px]:translate-x-0 max-[640px]:translate-y-0 max-[640px]:overflow-y-auto max-[640px]:rounded-b-none max-[640px]:pb-[env(safe-area-inset-bottom)]"
            >
                <DialogTitle class="sr-only">{{ $t("nav.more") }}</DialogTitle>
                <Link
                    v-for="item in phone.more"
                    :key="item.key"
                    class="flex min-h-12 flex-none items-center gap-2 px-6 text-body text-foreground no-underline"
                    :href="item.href!"
                    @click="moreOpen = false"
                >
                    <svg
                        class="size-4.25 flex-none fill-none stroke-ink-2 stroke-[1.6] [stroke-linecap:round] [stroke-linejoin:round]"
                        viewBox="0 0 24 24"
                        v-html="item.icon"
                    />
                    {{ item.label }}
                    <span v-if="item.count" class="ml-auto text-small tabular-nums text-ink-2">{{ item.count }}</span>
                </Link>
                <div class="my-1 h-px flex-none bg-[var(--rule)]" />
                <button
                    class="flex min-h-12 flex-none cursor-pointer items-center gap-2 border-0 bg-transparent px-6 text-left text-body text-foreground"
                    type="button"
                    @click="search"
                >
                    <svg class="size-4.25 flex-none fill-none stroke-ink-2 stroke-[1.6] [stroke-linecap:round]" viewBox="0 0 24 24">
                        <circle cx="11" cy="11" r="6.5" />
                        <path d="m16 16 4.5 4.5" />
                    </svg>
                    {{ $t("palette.search") }}
                </button>
                <Link class="flex min-h-12 flex-none items-center gap-2 px-6 text-body text-foreground no-underline" href="/hilfe" @click="moreOpen = false">
                    <svg class="size-4.25 flex-none fill-none stroke-ink-2 stroke-[1.6] [stroke-linecap:round]" viewBox="0 0 24 24">
                        <circle cx="12" cy="12" r="9" />
                        <path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.7.4-1 .9-1 1.7M12 17h.01" />
                    </svg>
                    {{ $t("help.open") }}
                </Link>
                <Link class="flex min-h-12 flex-none items-center gap-2 px-6 text-body font-semibold text-foreground no-underline" href="/profil" @click="moreOpen = false">
                    <span class="flex size-6 flex-none items-center justify-center rounded-full bg-sunk text-small font-semibold text-ink-2">{{ initials }}</span>
                    {{ user?.name }}
                </Link>
                <div class="flex items-center justify-between gap-2 px-6 py-2">
                    <span class="text-small font-semibold text-muted-foreground">{{ $t("nav.theme") }}</span>
                    <div class="flex items-center gap-1" role="group" :aria-label="$t('nav.theme')">
                        <button
                            v-for="option in themeOptions"
                            :key="option.value"
                            type="button"
                            class="min-h-11 cursor-pointer rounded-[var(--r)] border border-line-hover bg-background px-3 text-small font-semibold text-foreground"
                            :class="themeMode === option.value && 'border-foreground bg-foreground text-background'"
                            :aria-pressed="themeMode === option.value"
                            @click="setThemeMode(option.value)"
                        >
                            {{ $t(option.labelKey) }}
                        </button>
                    </div>
                </div>
                <button
                    class="flex min-h-12 flex-none cursor-pointer items-center border-0 bg-transparent px-6 text-left text-body text-foreground"
                    type="button"
                    @click="router.post('/logout')"
                >
                    {{ $t("common.signOut") }}
                </button>
            </DialogContent>
        </Dialog>

        <Toaster :position="phoneViewport ? 'top-center' : 'bottom-right'" rich-colors />
    </div>
</template>
