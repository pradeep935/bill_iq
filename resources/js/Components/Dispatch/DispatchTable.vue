<template>
  <div class="dispatch-table-wrap">
    <table>
      <thead>
        <tr>
          <th v-for="column in columns" :key="column.key" :class="{ num: column.num }">{{ column.label }}</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in rows" :key="`${row.row_type || row.reservation_number || row.transaction_type || 'row'}-${row.id}`" @click="$emit('open', row)">
          <td v-for="column in columns" :key="column.key" :data-label="column.label" :class="{ num: column.num, wide: column.wide }">
            <slot :name="`cell-${column.key}`" :row="row" :value="row[column.key]">{{ row[column.key] ?? '-' }}</slot>
          </td>
          <td class="actions-cell" @click.stop><slot name="actions" :row="row" /></td>
        </tr>
        <tr v-if="!rows.length"><td :colspan="columns.length + 1" class="empty">{{ emptyText }}</td></tr>
      </tbody>
    </table>
  </div>
</template>

<script setup>
defineProps({
  columns: { type: Array, required: true },
  rows: { type: Array, default: () => [] },
  emptyText: { type: String, default: 'No dispatch records found.' },
});
defineEmits(['open']);
</script>

<style scoped>
.dispatch-table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse}th{padding:12px 10px;background:#f8fafc;color:#69758a;border-bottom:1px solid #e7ecf2;text-align:left;white-space:nowrap;font-size:10px;font-weight:800;text-transform:uppercase}td{padding:12px 10px;border-bottom:1px solid #edf1f5;color:#27344c;white-space:nowrap;vertical-align:middle;font-size:13px}td.wide{white-space:normal;min-width:180px}.num{text-align:right}tbody tr{cursor:pointer}tbody tr:hover td{background:#f8fbff}.actions-cell{width:1%}.empty{padding:32px!important;text-align:center;color:#8490a2}
@media(max-width:760px){
thead{display:none}
table,tbody,tr,td{display:block;width:auto}
tr{margin-bottom:10px;padding:12px;border:1px solid #e3e9f2;border-radius:10px}
td{display:flex;justify-content:space-between;gap:12px;padding:3px 0;border:0;white-space:normal;text-align:right}
td.wide{min-width:0}
td::before{content:attr(data-label);color:#8490a2;font-size:11px;text-align:left}
td.actions-cell{width:auto;justify-content:flex-end;padding-top:8px}
td.actions-cell::before,td.empty::before{content:none}
}
</style>
