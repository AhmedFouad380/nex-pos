{{-- The payroll sheet (PayrollLinesRepeater): fixed column widths on a table wider than the page, scrolled sideways. --}}
<style>
    .payroll-sheet.fi-fo-table-repeater { overflow-x: auto; padding-bottom: 0.5rem; }
    @container (min-width: 36rem) {
        .payroll-sheet.fi-fo-table-repeater > table { table-layout: fixed; width: 100%; min-width: 2060px; }
        .payroll-sheet.fi-fo-table-repeater > table th.fi-fo-table-repeater-empty-header-cell { width: 64px; }
    }
</style>
