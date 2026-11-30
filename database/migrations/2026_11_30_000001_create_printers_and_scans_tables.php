<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Imprimantes réseau, documents scannés et impressions.
 * L'API (hébergement mutualisé) ne voit pas le réseau local : l'imprimante envoie ses scans par e-mail
 * ou dans un dossier FTP du serveur, et reçoit les impressions par e-mail (impression par e-mail du fabricant).
 * L'impression directe se fait depuis le poste, par la fenêtre d'impression du navigateur.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('printers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('location')->nullable();
            $table->string('model')->nullable();
            // Adresse IP ou nom sur le réseau local : lien vers la page de réglage de l'imprimante
            $table->string('network_address')->nullable();
            // Adresse d'impression par e-mail (HP ePrint, Epson Connect, Brother, Canon…)
            $table->string('print_email')->nullable();
            // Adresse d'expédition des scans par e-mail : sert à reconnaître l'imprimante
            $table->string('scan_sender')->nullable();
            // Sous-dossier où elle dépose ses scans (dossier FTP du serveur)
            $table->string('scan_folder', 100)->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index('updated_at');
        });

        Schema::create('scans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('path');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            // Empreinte SHA-256 du fichier : un scan n'est importé qu'une fois
            $table->char('hash', 64)->index();
            $table->string('source', 20); // email, folder, upload
            $table->foreignId('printer_id')->nullable()->constrained('printers')->nullOnDelete();
            $table->string('sender')->nullable();
            $table->string('subject')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->string('status', 20)->default('new'); // new, attached, ignored
            $table->foreignId('document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['status', 'received_at']);
            $table->index('updated_at');
        });

        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('printer_id')->constrained('printers')->cascadeOnDelete();
            $table->foreignId('document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->string('name');
            $table->unsignedSmallInteger('copies')->default(1);
            $table->unsignedBigInteger('size')->default(0);
            $table->string('status', 20); // sent, failed
            $table->string('error', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['printer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_jobs');
        Schema::dropIfExists('scans');
        Schema::dropIfExists('printers');
    }
};
