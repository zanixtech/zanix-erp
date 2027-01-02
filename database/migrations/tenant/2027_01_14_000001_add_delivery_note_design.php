<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The delivery note's own design (Aga, 2027-01-02): the order it is for, who delivers it, who received it, and what
 * came back because the customer didn't take it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_notes', function (Blueprint $table) {
            $table->foreignId('sales_order_id')->nullable()->index()->constrained('sales_orders');
            $table->foreignId('delivery_van_id')->nullable()->index()->constrained('warehouses');
            $table->string('received_by', 140)->nullable();
            $table->date('received_on')->nullable();
        });
        Schema::table('delivery_note_items', function (Blueprint $table) {
            $table->decimal('came_back_qty', 21, 9)->default(0);
            $table->text('came_back_serials')->nullable();
        });

        // Until now nobody was asked, so what was submitted counts as received.
        DB::table('delivery_notes')->where('docstatus', 1)->update(['received_on' => DB::raw('posting_date')]);
        // A note made from one order is that order's.
        DB::statement(<<<'SQL'
            update delivery_notes n set sales_order_id = o.order_id
            from (select r.parent_id, min(s.parent_id) as order_id from delivery_note_items r join sales_order_items s on s.id = r.so_detail_id
                  where r.parent_type = 'delivery_note' group by r.parent_id having count(distinct s.parent_id) = 1) o
            where o.parent_id = n.id
            SQL);
        // Delivered after its order was invoiced: nothing is left to invoice.
        DB::statement(<<<'SQL'
            update delivery_notes n set status = 'Completed', per_billed = 100
            where n.docstatus = 1 and n.status = 'To Bill'
              and exists (select 1 from delivery_note_items r where r.parent_type = 'delivery_note' and r.parent_id = n.id)
              and not exists (select 1 from delivery_note_items r left join sales_order_items s on s.id = r.so_detail_id
                where r.parent_type = 'delivery_note' and r.parent_id = n.id and r.qty > r.billed_qty and (s.id is null or s.delivered_qty > s.billed_qty))
            SQL);
    }

    public function down(): void
    {
        Schema::table('delivery_note_items', fn (Blueprint $table) => $table->dropColumn(['came_back_qty', 'came_back_serials']));
        Schema::table('delivery_notes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_order_id');
            $table->dropConstrainedForeignId('delivery_van_id');
            $table->dropColumn(['received_by', 'received_on']);
        });
    }
};
