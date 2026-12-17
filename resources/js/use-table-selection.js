import { computed, ref, watch } from 'vue';

export function useTableSelection(rows) {
    const selectedIds = ref([]);
    const allSelected = computed(() => rows().length > 0 && rows().every(row => selectedIds.value.includes(row.id)));
    function toggleAll() {
        selectedIds.value = allSelected.value ? [] : rows().map(row => row.id);
    }
    function clearSelection() { selectedIds.value = []; }
    watch(rows, clearSelection);
    return { selectedIds, allSelected, toggleAll, clearSelection };
}
