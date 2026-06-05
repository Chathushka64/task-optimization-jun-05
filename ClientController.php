<?php

namespace App\Http\Controllers;

use App\Models\ClientExtraDetail;
use App\Models\DocumentViewsModel;
use App\Models\DocsModel;
use App\Models\ShareDocs;
use App\Models\Sign;
use App\Models\Survey;
use App\Models\User;
use App\Models\UserVerificationDoc;
use App\Support\AppSupport;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class ClientController extends Controller
{
    public function view(Request $request)
    {
        if (!$request->has('phone')) {
            return redirect('dashboard')->with('error', 'Invalid Request');
        }

        $company = AppSupport::getCompanyOfAuthUser();
        $phone = $request->phone;
        $client = User::where('phone', $phone)->firstOrFail();

        $clientId = $client->id;
        $companyId = $company->id;

        $extraDetails = ClientExtraDetail::where('user_id', $clientId)->first();
        $extraDetailsFields = $extraDetails ? json_decode($extraDetails->additional_fields, true) : [];

        $documentViewsDocs = DocumentViewsModel::select([
                'id',
                'user_id',
                'sender_id',
                'status',
                'doc_hash',
                'created_at',
                'document_id',
            ])
            ->where('user_id', $clientId)
            ->where('sender_id', $companyId)
            ->whereIn('status', ['accepted', 'survey'])
            ->with(['docsData:id,text,archived_at'])
            ->get();

        $sentDocuments = DocsModel::select(['id', 'user_id', 'sent_by', 'text', 'doc_token', 'created_at'])
            ->where('user_id', $clientId)
            ->where('sent_by', $companyId)
            ->get();

        $signedDocuments = Sign::select(['id', 'user_id', 'sender_id', 'name', 'hash', 'created_at'])
            ->where('user_id', $clientId)
            ->where('sender_id', $companyId)
            ->get();

        $sharedDocuments = ShareDocs::select(['id', 'user_id', 'business_id', 'document_id', 'created_at'])
            ->where('user_id', $clientId)
            ->where('business_id', $companyId)
            ->with(['docsData:id,text'])
            ->get();

        $verificationDocs = UserVerificationDoc::select([
                'id',
                'id_path',
                'selfie_path',
                'verification_date',
                'created_at',
                'completion_id',
                'user_id',
                'is_verified',
            ])
            ->where('user_id', $clientId)
            ->whereNotNull('completion_id')
            ->get()
            ->groupBy('completion_id');

        $documentsA = $documentViewsDocs->map(function ($doc) {
            $type = $doc->status === 'survey' ? 'Survey' : 'Requested';

            return (object) [
                'name' => optional($doc->docsData)->text,
                'type' => $type,
                'path' => 'document/' . $doc->doc_hash,
                'created_at' => $doc->created_at,
                'docs_table_id' => optional($doc->docsData)->id,
                'archived_at' => optional($doc->docsData)->archived_at,
            ];
        });

        $documentsB = $sentDocuments->map(fn ($doc) => (object) [
            'docs_table_id' => $doc->id,
            'name' => $doc->text,
            'type' => 'Sent',
            'path' => 'sent_document/' . $doc->doc_token,
            'created_at' => $doc->created_at,
        ]);

        $documentsC = $signedDocuments->map(fn ($doc) => (object) [
            'name' => $doc->name,
            'type' => 'Signed',
            'path' => 'sign/' . $doc->hash,
            'created_at' => $doc->created_at,
            'docs_table_id' => $doc->hash,
        ]);

        $documentsD = $sharedDocuments->map(fn ($doc) => (object) [
            'name' => optional($doc->docsData)->text,
            'type' => 'Shared',
            'path' => 'share_document/' . $doc->id,
            'created_at' => $doc->created_at,
            'docs_table_id' => optional($doc->docsData)->id,
        ]);

        $documentsE = $verificationDocs->map(function ($group) {
            $idDocument = $group->first(fn ($item) => !empty($item->id_path));
            $selfieDocument = $group->first(fn ($item) => !empty($item->selfie_path));

            $idPath = $idDocument->id_path ?? null;
            $selfiePath = $selfieDocument->selfie_path ?? null;

            if (!$idPath || !$selfiePath) {
                return null;
            }

            $idHash = self::resolveFileHash($idPath);
            $imageHash = self::resolveFileHash($selfiePath);

            if (!Storage::disk('temp')->exists("$idHash-$imageHash.pdf")) {
                AppSupport::createPDFWithIDandSelfie(
                    $idDocument,
                    $selfieDocument,
                    $idHash,
                    $imageHash,
                    $selfieDocument->is_verified
                );
            }

            $record = $group->first();

            return (object) [
                'name' => 'Verification Doc_' . $record->verification_date,
                'type' => 'Verification',
                'path' => "verification/$idHash-$imageHash?user_id={$record->user_id}"
                    . "&completion_id={$record->completion_id}"
                    . "&id_hash={$idHash}&image_hash={$imageHash}",
                'is_verified' => (bool) $record->is_verified,
                'created_at' => $record->created_at,
                'docs_table_id' => "users/{$record->user_id}/completion_id/{$record->completion_id}"
                    . "/id_hash/{$idHash}/image_hash/{$imageHash}",
            ];
        });

        $mergedDocuments = $documentsA
            ->concat($documentsB)
            ->concat($documentsC)
            ->concat($documentsD)
            ->concat($documentsE->filter())
            ->unique('docs_table_id')
            ->values();

        $page = $request->input('page', 1);
        $mergedDocuments = $this->paginate_array(
            $mergedDocuments,
            8,
            $page,
            ['path' => $request->url() . '?phone=' . $phone]
        );

        $surveyQuery = Survey::select(
                'surveys.*',
                'questionsets.title',
                'questionsets.id as questionSetId',
                'questionsets.type as questionSetType',
                'users.first_name',
                'users.last_name'
            )
            ->join('questionsets', 'questionsets.id', '=', 'surveys.formId')
            ->join('users', 'users.id', '=', 'surveys.userId')
            ->where('questionsets.businessId', $companyId)
            ->where('surveys.userId', $clientId);

        if ($request->filled('question_set')) {
            $surveyQuery->where('questionsets.title', 'LIKE', '%' . $request->question_set . '%');
        }

        if ($request->filled('application_status')) {
            $surveyQuery->where('surveys.application_status', $request->application_status);
        }

        $surveys = $surveyQuery->orderByDesc('surveys.created_at')->paginate();

        return view('client.info', [
            'phone' => $client->phone,
            'clientName' => $client->first_name . ' ' . $client->last_name,
            'documentViewsDocs' => $mergedDocuments,
            'surveys' => $surveys,
            'extraDetailsFields' => $extraDetailsFields,
        ]);
    }

    private static function resolveFileHash(string $path): string
    {
        $ext = pathinfo($path, PATHINFO_EXTENSION);

        return $ext === 'verime'
            ? pathinfo(pathinfo($path, PATHINFO_FILENAME), PATHINFO_FILENAME)
            : pathinfo($path, PATHINFO_FILENAME);
    }

    public function paginate_array($items, int $perPage = 8, $page = null, array $options = []): LengthAwarePaginator
    {
        $page = $page ?: (Paginator::resolveCurrentPage() ?: 1);
        $items = $items instanceof Collection ? $items : Collection::make($items);

        return new LengthAwarePaginator(
            $items->forPage($page, $perPage),
            $items->count(),
            $perPage,
            $page,
            $options
        );
    }
}
