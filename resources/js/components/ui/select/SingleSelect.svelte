<script module lang="ts">
    export interface SelectItemDefinition {
        /** The value of the select item. This is the value that will be set on the select when the item is selected. */
        value: string;
        /** The label of the select item. This is the text that will be displayed in the select content. */
        label: string;
        /** Whether the item is disabled. Disabled items cannot be selected and have a different style. */
        disabled?: boolean;
        /** Optional group label. If provided, items with the same group label will be grouped together in the select content. */
        groupLabel?: string;
    }

    export interface ItemSnippetProps {
        /** The item being rendered. */
        item: SelectItemDefinition,
        /** Whether this item is currently selected. */
        selected: boolean
    }
</script>
<!--
  @component Single-value select dropdown. On mobile (narrower than `md`)
  renders as a BottomSheet; on desktop as a floating dropdown. Supports plain
  lists and grouped items (via `groupLabel` on each item), a custom trigger
  snippet, and a custom item rendering snippet via `itemSnippet`. Set
  `searchable` to add a sticky search field for filtering long lists.
-->
<script lang="ts">
    import {mergeProps, Select as SelectPrimitive, type WithoutChildren} from 'bits-ui';
    import {tick, untrack, type ComponentProps, type Snippet} from 'svelte';
    import SnippetOrString from '$lib/components/util/snippetOrString/SnippetOrString.svelte';
    import SnippetOrStringTrigger from '$lib/components/util/snippetOrString/SnippetOrStringTrigger.svelte';
    import BottomSheet from '$lib/components/ui/sheet/BottomSheet.svelte';
    import Breakpoint from '$lib/components/util/breakpoints/Breakpoint.svelte';
    import {useBreakpoint} from '$lib/components/util/breakpoints/useBreakpoint.svelte.js';
    import ChevronDownIcon from '$lib/components/ui/icons/iconset/ChevronDownIcon.svelte';
    import SearchIcon from '$lib/components/ui/icons/iconset/SearchIcon.svelte';
    import Cancel01Icon from '$lib/components/ui/icons/iconset/Cancel01Icon.svelte';


    type Props = Omit<WithoutChildren<SelectPrimitive.RootProps>, 'type' | 'items'> & Partial<{
        /** The list of items to display in the select. Each item should have a unique value. */
        items: SelectItemDefinition[];
        /** A snippet used to render each item. The snippet will receive the item and whether it is selected as props. If not provided a default item will be rendered */
        itemSnippet: Snippet<[ItemSnippetProps]>;
        /** Props to pass to the select trigger. */
        triggerProps?: ComponentProps<typeof SelectPrimitive.Trigger>;
        /** Content to display inside the select trigger. If not provided, the currently selected value will be displayed. */
        trigger?: string | Snippet<[{ props: Record<string, any>, Value: typeof SelectPrimitive.Value }]>;
        /** Similar to trigger, but keeps the default styling of the trigger. The snippet can be used to completely customize the label inside the trigger */
        triggerValue?: Snippet<[{ selection: Record<string, any> }]>;
        /** Props to pass to the select content. */
        contentProps?: ComponentProps<typeof SelectPrimitive.Content>;
        /** Text shown when nothing is selected. */
        placeholder?: string;
        /** Adds a search field at the top of the content for filtering the items. */
        searchable?: boolean;
        /** Placeholder text for the search field. */
        searchPlaceholder?: string;
        /** Accessible label for the clear-search button. */
        clearSearchLabel?: string;
        /** Text shown when the search has no matches. */
        noResultsText?: string;
    }>

    let {
        value = $bindable(),
        items,
        itemSnippet: itemSnippet,
        triggerProps = {},
        trigger,
        triggerValue,
        contentProps = {},
        placeholder,
        searchable = false,
        searchPlaceholder = 'Search…',
        clearSearchLabel = 'Clear search',
        noResultsText,
        onValueChange,
        ...restProps
    }: Props = $props();

    let triggerElement = $state<HTMLButtonElement>();
    let contentElement = $state<HTMLElement | null>(null);
    let searchInput = $state<HTMLInputElement>();
    let searchValue = $state('');
    let searchFocused = $state(false);
    let searchActive = false;
    let highlightedValue = $state<string | null>(null);
    let contentAlign: 'start' | 'end' = $state('start');
    let open = $state(false);
    let wasOpen = false;

    const breakpoint = useBreakpoint();

    function updateContentAlign() {
        if (!triggerElement) {
            return;
        }

        const triggerRect = triggerElement.getBoundingClientRect();
        const triggerCenter = triggerRect.left + triggerRect.width / 2;
        contentAlign = triggerCenter < window.innerWidth / 2 ? 'start' : 'end';
    }

    const normalizedQuery = $derived(searchValue.trim().toLowerCase());

    const filteredItems = $derived.by(() => {
        const allItems = items ?? [];
        if (!normalizedQuery) {
            return allItems;
        }

        const terms = normalizedQuery.split(/\s+/).filter(term => term.length > 0);
        return allItems.filter(item => {
            const haystack = [item.label, item.groupLabel, item.value]
                .filter(value => Boolean(value))
                .join(' ')
                .toLowerCase();
            return terms.every(term => haystack.includes(term));
        });
    });

    const hasGroups = $derived.by(() => filteredItems.some(item => item.groupLabel));
    const groupedItems = $derived.by(() => {
        if (!hasGroups) {
            return [];
        }
        const groups = new Map<string | null, SelectItemDefinition[]>();
        for (const item of filteredItems) {
            const groupLabel = item.groupLabel || '?';
            if (!groups.has(groupLabel)) {
                groups.set(groupLabel, []);
            }
            groups.get(groupLabel)!.push(item);
        }

        return Array.from(groups.keys())
            .sort((a, b) => a!.localeCompare(b!))
            .map(groupLabel => ({
                groupLabel,
                items: groups.get(groupLabel)!.sort((a, b) => a.label.localeCompare(b.label))
            }));
    });

    const flatFilteredItems = $derived.by(() =>
        hasGroups ? groupedItems.flatMap(group => group.items) : filteredItems
    );
    const navigableItems = $derived(flatFilteredItems.filter(item => !item.disabled));

    const contentClasses = $derived.by(() => {
        const classes = ['select-content'];
        if (searchable) {
            classes.push('select-content--searchable');
        }
        if (searchFocused) {
            classes.push('select-content--search-focus');
        }
        return classes.join(' ');
    });

    const fullContentProps = $derived.by(() => mergeProps(
        {
            side: 'bottom',
            align: contentProps.align ?? contentAlign,
            sideOffset: 4,
            class: contentClasses
        },
        contentProps
    ));

    function selectItem(item: SelectItemDefinition) {
        if (item.disabled) {
            return;
        }
        value = item.value;
        (onValueChange as ((value: string) => void) | undefined)?.(item.value);
        open = false;
    }

    function clearSearch() {
        searchValue = '';
        highlightedValue = null;
        searchInput?.focus();
    }

    function handleSearchKeydown(event: KeyboardEvent) {
        // The search field owns the keyboard while it is focused. Keep the
        // composer's global shortcuts (and the select's typeahead) out of it.
        event.stopPropagation();

        if (event.isComposing) {
            return;
        }

        const navigable = navigableItems;

        switch (event.key) {
            case 'ArrowDown': {
                event.preventDefault();
                if (navigable.length === 0) {
                    return;
                }
                const currentIndex = navigable.findIndex(item => item.value === highlightedValue);
                const nextIndex = currentIndex < 0 ? 0 : (currentIndex + 1) % navigable.length;
                highlightedValue = navigable[nextIndex].value;
                return;
            }
            case 'ArrowUp': {
                event.preventDefault();
                if (navigable.length === 0) {
                    return;
                }
                const currentIndex = navigable.findIndex(item => item.value === highlightedValue);
                const nextIndex = currentIndex <= 0 ? navigable.length - 1 : currentIndex - 1;
                highlightedValue = navigable[nextIndex].value;
                return;
            }
            case 'Enter': {
                event.preventDefault();
                const item = navigable.find(candidate => candidate.value === highlightedValue)
                    ?? (normalizedQuery ? navigable[0] : undefined);
                if (item) {
                    selectItem(item);
                }
                return;
            }
            case 'Escape': {
                event.preventDefault();
                open = false;
                return;
            }
            case 'Tab': {
                // Move focus back to the trigger so the browser's default Tab
                // action continues from there instead of losing focus.
                triggerElement?.focus();
                open = false;
                return;
            }
            default:
                return;
        }
    }

    // Reset the query whenever the select is opened so it always starts fresh.
    $effect(() => {
        if (open && !wasOpen) {
            searchValue = '';
            highlightedValue = null;
            if (searchable && !breakpoint.is('bpSmallerThanMd')) {
                tick().then(() => {
                    if (open) {
                        searchInput?.focus();
                    }
                });
            }
        }
        wasOpen = open;
    });

    // Keep a sensible keyboard target as the result list changes.
    $effect(() => {
        if (!searchable) {
            return;
        }
        if (!normalizedQuery) {
            highlightedValue = null;
            return;
        }
        const current = untrack(() => highlightedValue);
        if (!current || !navigableItems.some(item => item.value === current)) {
            highlightedValue = navigableItems[0]?.value ?? null;
        }
    });

    // Scroll the active result into view without moving the whole page.
    $effect(() => {
        const targetValue = highlightedValue;
        if (!targetValue || !contentElement) {
            return;
        }
        tick().then(() => {
            if (highlightedValue !== targetValue || !contentElement) {
                return;
            }
            const target = Array.from(contentElement.querySelectorAll<HTMLElement>('[data-value]'))
                .find(element => element.dataset.value === targetValue);
            target?.scrollIntoView({block: 'nearest'});
        });
    });

    // If the search field had focus when the select closed (for example after
    // selecting a result), put focus back on the trigger instead of dropping it
    // to the body. Outside clicks blur the field first, so they are unaffected.
    $effect(() => {
        if (open) {
            return;
        }
        tick().then(() => {
            if (!open && searchActive) {
                triggerElement?.focus();
            }
        });
    });

</script>

{#snippet itemWrap(item: SelectItemDefinition)}
    <SelectPrimitive.Item
        value={item.value}
        disabled={item.disabled}
        label={item.label}
        onHighlight={() => {
            if (searchable && !item.disabled) {
                highlightedValue = item.value;
            }
        }}
        onUnhighlight={() => {
            if (highlightedValue === item.value) {
                highlightedValue = null;
            }
        }}
        class={{
            'select-item': true,
            'select-item-grouped': hasGroups,
            'select-item-search-highlighted': highlightedValue === item.value
        }}
    >
        {#snippet children({selected})}
            {#if itemSnippet}
                {@render itemSnippet({item, selected})}
            {:else}
                {item.label}
                {#if selected}
                    (x)
                {/if}
            {/if}
        {/snippet}
    </SelectPrimitive.Item>
{/snippet}

{#snippet viewport()}
    <SelectPrimitive.Viewport class="select-viewport">
        {#if filteredItems.length === 0}
            {#if noResultsText}
                <div class="select-empty">{noResultsText}</div>
            {/if}
        {:else if hasGroups}
            {#each groupedItems as {groupLabel, items} (groupLabel)}
                <div class="select-group" data-group={groupLabel}>
                    <div class="select-group-label">
                        <SnippetOrString value={groupLabel ?? ''}/>
                    </div>
                    {#each items as item (item.value)}
                        {@render itemWrap(item)}
                    {/each}
                </div>
            {/each}
        {:else}
            {#each filteredItems as item (item.value)}
                {@render itemWrap(item)}
            {/each}
        {/if}
    </SelectPrimitive.Viewport>
{/snippet}

{#snippet searchField()}
    {#if searchable}
        <div class="select-search-row">
            <div class="select-search">
                <SearchIcon size={14} class="select-search-icon" aria-hidden="true"/>
                <input
                    bind:this={searchInput}
                    bind:value={searchValue}
                    type="search"
                    class="select-search-input"
                    placeholder={searchPlaceholder}
                    aria-label={searchPlaceholder}
                    autocomplete="off"
                    autocapitalize="off"
                    spellcheck="false"
                    onfocus={() => {
                        searchActive = true;
                        searchFocused = true;
                    }}
                    onblur={() => {
                        searchActive = false;
                        searchFocused = false;
                    }}
                    onkeydown={handleSearchKeydown}
                />
                {#if searchValue}
                    <button
                        type="button"
                        class="select-search-clear"
                        aria-label={clearSearchLabel}
                        onclick={clearSearch}
                        onmousedown={(event) => event.preventDefault()}
                    >
                        <Cancel01Icon size={12} aria-hidden="true"/>
                    </button>
                {/if}
            </div>
        </div>
    {/if}
{/snippet}

<SelectPrimitive.Root
    bind:open
    bind:value={value as never}
    items={items}
    onValueChange={onValueChange as any}
    {...mergeProps({type: 'single'}, restProps) as any}
>
    <SelectPrimitive.Trigger {...triggerProps}>
        {#snippet child({props})}
            {#if trigger}
                <SnippetOrStringTrigger value={trigger} snippetArgs={{props, Value: SelectPrimitive.Value}}/>
            {:else}
                <button
                    type="button"
                    bind:this={triggerElement}
                    {...mergeProps({
                        class: 'select-trigger',
                        onfocus: updateContentAlign,
                        onpointerdown: updateContentAlign
                    }, props)}
                >
                    <ChevronDownIcon size={18} class="select-trigger-chevron"/>
                    {#if !value && placeholder}
                        {placeholder}
                    {:else}
                        {#if triggerValue}
                            <SelectPrimitive.Value>
                                {#snippet child(props)}
                                    {@render triggerValue(props)}
                                {/snippet}
                            </SelectPrimitive.Value>
                        {:else}
                            <SelectPrimitive.Value/>
                        {/if}
                    {/if}
                </button>
            {/if}
        {/snippet}
    </SelectPrimitive.Trigger>
    <Breakpoint>
        {#snippet bpSmallerThanMd()}
            <SelectPrimitive.Portal disabled={true}>
                <BottomSheet
                    bind:open={open}
                    title={placeholder}
                    contentProps={{
                        trapFocus: false,
                        onOpenAutoFocus: (event) => {
                            // Don't focus the content when opening the sheet, keep the focus on the trigger element.
                            // We need this in order to keep the keyboard navigation working.
                            event.preventDefault();
                            triggerElement?.focus();
                        }
                    }}
                >
                    <SelectPrimitive.ContentStatic
                        {...mergeProps(fullContentProps, {class: 'select-content--sheet'}) as any}
                        bind:ref={contentElement}
                    >
                        {@render searchField()}
                        {@render viewport()}
                    </SelectPrimitive.ContentStatic>
                </BottomSheet>
            </SelectPrimitive.Portal>
        {/snippet}
        {#snippet children()}
            <SelectPrimitive.Portal>
                <SelectPrimitive.Content
                    {...mergeProps(fullContentProps, {class: 'select-content--dropdown'})}
                    bind:ref={contentElement}
                >
                    {@render searchField()}
                    {@render viewport()}
                </SelectPrimitive.Content>
            </SelectPrimitive.Portal>
        {/snippet}
    </Breakpoint>
</SelectPrimitive.Root>

<style>
    .select-trigger {
        display: flex;
        font-size: var(--font-size-xs);
        background: var(--color-bg-secondary);
        border: 1px solid transparent;
        border-radius: var(--corner-full);
        padding: var(--space-1) var(--space-4) var(--space-1) var(--space-2);
        align-items: center;
        gap: var(--space-1);
        color: var(--color-text);
        white-space: nowrap;
        justify-content: space-between;
        transition: background-color var(--duration-fast, 150ms) var(--easing-default);

        &:not([disabled]) {
            cursor: pointer;
        }

        &[disabled] {
            cursor: not-allowed;
        }

        &:hover {
            background-color: color-mix(in oklch, var(--color-bg-secondary) 95%, var(--color-surface-invert));
        }

        &[data-placeholder] {
            color: var(--color-text-muted);
        }

        &[data-state="open"] :global(.select-trigger-chevron) {
            transform: rotate(-180deg);
        }
    }

    .select-trigger:hover,
    .select-trigger[data-state="open"] {
        background: var(--color-hover);
    }

    :global(.select-trigger-chevron) {
        transition: transform var(--duration-fast, 150ms) var(--easing-default);
        flex-shrink: 0;
        color: var(--color-text-muted);
    }

    :global(.select-content.select-content--dropdown) {
        --select-bg: var(--color-surface-raised);

        z-index: 50;
        position: relative;
        max-height: calc(var(--bits-floating-available-height, 999px) - var(--space-4));
        overflow: hidden;
        border-radius: var(--corner-md);
        border: var(--border);
        background-color: var(--select-bg);
        box-shadow: var(--elevation-2);
        padding: var(--space-1, 0.25rem);

        &[data-state="open"] {
            animation: select-in 120ms var(--easing-default, ease);
        }

        &[data-state="closed"] {
            animation: select-out 100ms var(--easing-default, ease);
        }
    }

    :global(.select-viewport) {
        padding: 0;
        min-height: 0;
    }

    /* ── Search field ─────────────────────────────────────────────────── */

    .select-search-row {
        flex-shrink: 0;
        padding-bottom: var(--space-1);
    }

    .select-search {
        display: flex;
        align-items: center;
        gap: var(--space-1_5);
        padding: var(--space-1_5) var(--space-2);
        background: transparent;
        border: none;
        border-radius: 0;
    }

    :global(.select-search-icon) {
        flex-shrink: 0;
        color: var(--color-text-muted);
    }

    .select-search-input {
        flex: 1;
        min-width: 0;
        padding: 0;
        border: none;
        background: transparent;
        color: var(--color-text);
        font-family: inherit;
        font-size: var(--font-size-xs);
        line-height: 1.35;
        outline: none;

        &::placeholder {
            color: var(--color-text-muted);
        }

        &::-webkit-search-cancel-button,
        &::-webkit-search-decoration {
            -webkit-appearance: none;
            appearance: none;
        }
    }

    .select-search-clear {
        display: inline-flex;
        flex-shrink: 0;
        align-items: center;
        justify-content: center;
        width: 1.25rem;
        height: 1.25rem;
        padding: 0;
        border: none;
        border-radius: var(--corner-full);
        background: transparent;
        color: var(--color-text-muted);
        cursor: pointer;

        &:hover {
            color: var(--color-text);
            background-color: var(--color-hover);
        }

        &:focus-visible {
            outline: 1px solid var(--color-focus-ring);
        }
    }

    :global(.select-empty) {
        padding: var(--space-4) var(--space-2);
        color: var(--color-text-muted);
        font-size: var(--font-size-xs);
        text-align: center;
    }

    :global(.select-group-label) {
        padding-inline: var(--space-2);
        padding-top: var(--space-2);
        padding-bottom: var(--space-1);
        font-size: var(--font-size-xxs);
        font-weight: var(--font-weight-medium, 500);
        letter-spacing: 0.05em;
        text-transform: uppercase;
        color: var(--color-text-muted);
    }

    :global(.select-item) {
        display: flex;
        align-items: center;
        border-radius: var(--corner-sm);
        padding: var(--space-1);
        font-size: var(--font-size-xs);
        outline: none;
        cursor: pointer;
        transition: background-color var(--duration-fast, 150ms) var(--easing-default);

        &:global(.select-item-grouped) {
            padding-left: var(--space-4);
        }

        &[data-disabled] {
            color: var(--color-text-disabled);
            cursor: not-allowed;
        }

        &[data-highlighted] {
            background-color: var(--color-surface);
            font-weight: var(--font-weight-medium, 500);
        }

        &[data-selected] {
            background-color: var(--color-highlight);
            font-weight: var(--font-weight-medium, 500);
        }
    }

    :global(.select-item.select-item-search-highlighted:not([data-selected])) {
        background-color: var(--color-surface);
        font-weight: var(--font-weight-medium, 500);
    }

    /* While typing, the search field owns the highlight. Hide the underlying
       listbox highlight so two rows never look active at the same time. */
    :global(.select-content--search-focus .select-item[data-highlighted]:not([data-selected])) {
        background-color: transparent;
        font-weight: inherit;
    }

    @keyframes select-in {
        from {
            opacity: 0;
            scale: 0.97;
        }
        to {
            opacity: 1;
            scale: 1;
        }
    }

    @keyframes select-out {
        from {
            opacity: 1;
            scale: 1;
        }
        to {
            opacity: 0;
            scale: 0.97;
        }
    }

    /* ── Mobile bottom-sheet list ─────────────────────────────────────── */

    :global(.select-content.select-content--sheet) {
        :global(.select-group-label) {
            padding: var(--space-2) var(--space-2) var(--space-1);
            font-size: var(--font-size-xxs);
        }

        :global(.select-group + .select-group) {
            margin-top: var(--space-3);
        }

        :global(.select-item) {
            gap: var(--space-2);
            width: 100%;
            min-height: 2.75rem;
            padding: var(--space-2);
            font-size: var(--font-size-sm);
        }
    }

    :global(.select-content.select-content--sheet) .select-search-row {
        position: sticky;
        top: 0;
        z-index: 1;
        background-color: var(--sheet-bg, var(--color-surface-raised));
    }

    :global(.select-content.select-content--sheet) .select-search {
        padding: var(--space-2) var(--space-2_5);
    }

    :global(.select-content.select-content--sheet) .select-search-input {
        font-size: var(--font-size-sm);
    }

    :global(.select-content.select-content--sheet) .select-search-clear {
        width: 1.75rem;
        height: 1.75rem;
    }
</style>
