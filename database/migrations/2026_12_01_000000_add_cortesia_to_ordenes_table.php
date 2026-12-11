<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
  public function up()
  {
    Schema::table('ordenes', function (Blueprint $table) {
      $table->tinyInteger('es_cortesia')->default(0)->after('nro_cotizacion');
      $table->integer('id_orden_relacionada')->nullable()->after('es_cortesia');
      $table->index('id_orden_relacionada');
    });
  }

  public function down()
  {
    Schema::table('ordenes', function (Blueprint $table) {
      $table->dropIndex(['id_orden_relacionada']);
      $table->dropColumn(['es_cortesia', 'id_orden_relacionada']);
    });
  }
};
