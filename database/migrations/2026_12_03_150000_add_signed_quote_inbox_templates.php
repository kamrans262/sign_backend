<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Detailed copy is restricted to the authenticated inbox. Existing
        // generic document.signed push templates keep lock-screen data private.
        $examples = [
            'en' => ['Quotation signed!', '{customer_name} has signed your quotation {quote_number}. Tap to view the signed document.'],
            'fr' => ['Devis signé !', '{customer_name} a signé votre devis {quote_number}. Touchez pour consulter le document signé.'],
            'de' => ['Offerte unterschrieben!', '{customer_name} hat Ihre Offerte {quote_number} unterschrieben. Tippen Sie, um das Dokument zu öffnen.'],
            'it' => ['Preventivo firmato!', '{customer_name} ha firmato il preventivo {quote_number}. Tocca per visualizzare il documento firmato.'],
        ];
        foreach ($examples as $locale => [$title, $body]) {
            if (DB::table('m20_notification_templates')->where('template_key','quote.signed')
                ->where('channel','in_app')->where('locale',$locale)->exists()) continue;
            $now = now();
            $id = DB::table('m20_notification_templates')->insertGetId([
                'template_key'=>'quote.signed', 'category'=>'document',
                'channel'=>'in_app', 'locale'=>$locale,
                'allowed_variables'=>json_encode(['customer_name','quote_number'], JSON_THROW_ON_ERROR),
                'draft_title'=>$title, 'draft_body'=>$body, 'draft_revision'=>1,
                'enabled'=>true, 'created_at'=>$now, 'updated_at'=>$now,
            ]);
            $revision = DB::table('m20_notification_template_revisions')->insertGetId([
                'template_id'=>$id, 'revision'=>1, 'title'=>$title, 'body'=>$body,
                'action'=>'seed', 'created_at'=>$now,
            ]);
            DB::table('m20_notification_templates')->where('id',$id)
                ->update(['published_revision_id'=>$revision]);
        }
    }

    public function down(): void
    {
        // Preserve published notification templates and existing inbox history.
    }
};
