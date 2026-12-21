<?php

declare(strict_types=1);

namespace Samples\ISVWithFormAndOneClickSendMergeFields;

use App\Http\Controllers\SampleControllerInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SignNow\Api\Document\Request\Data\Field;
use SignNow\Api\DocumentGroup\Request\DocumentGroupGet;
use SignNow\Api\DocumentGroup\Request\DocumentGroupRecipientsGet;
use SignNow\Api\DocumentGroup\Request\DownloadDocumentGroupPost;
use SignNow\Api\DocumentGroup\Response\DocumentGroupGet as DocumentGroupGetResponse;
use SignNow\Api\DocumentGroup\Response\DocumentGroupRecipientsGet as DocumentGroupRecipientsGetResponse;
use SignNow\Api\DocumentGroup\Response\DownloadDocumentGroupPost as DownloadDocumentGroupPostResponse;
use SignNow\Api\Document\Request\DocumentGet;
use SignNow\Api\Document\Response\DocumentGet as DocumentGetResponse;
use SignNow\Api\DocumentGroupTemplate\Request\DocumentGroupTemplatePost;
use SignNow\Api\DocumentGroupTemplate\Response\DocumentGroupTemplatePost as DocumentGroupTemplatePostResponse;
use SignNow\Api\DocumentGroupInvite\Request\GroupInvitePost;
use SignNow\Api\DocumentGroupInvite\Response\GroupInvitePost as GroupInvitePostResponse;
use SignNow\Api\DocumentGroupInvite\Request\Data\InviteStep\InviteStep;
use SignNow\Api\DocumentGroupInvite\Request\Data\InviteStep\InviteStepCollection;
use SignNow\Api\DocumentGroupInvite\Request\Data\InviteStep\InviteAction;
use SignNow\Api\DocumentGroupInvite\Request\Data\InviteStep\InviteActionCollection;
use SignNow\Api\DocumentGroupInvite\Request\Data\InviteStep\InviteEmail;
use SignNow\Api\DocumentGroupInvite\Request\Data\InviteStep\InviteEmailCollection;
use SignNow\Api\DocumentGroupInvite\Request\Data\CcCollection;
use SignNow\Api\DocumentGroupInvite\Request\GroupInviteGet;
use SignNow\Api\DocumentGroupInvite\Response\GroupInviteGet as GroupInviteGetResponse;
use SignNow\Api\Document\Request\DocumentPut;
use SignNow\Api\Document\Request\Data\FieldCollection;
use SignNow\Api\Document\Request\Data\TextCollection;
use SignNow\Api\Document\Request\Data\Text;
use SignNow\ApiClient;
use SignNow\Sdk;
use SplFileInfo;
use Symfony\Component\HttpFoundation\Response;

class SampleController implements SampleControllerInterface
{
    /**
     * Document Group Template ID (DGT ID) for cloning a document group.
     */
    private const DOCUMENT_GROUP_TEMPLATE_ID = '422444d27b8c4d2eac2bb4a093048bc4d3fe03b9';

    /**
     * Render and return the index HTML view for the sample.
     *
     * @param Request $request The incoming HTTP request.
     * @return Response The HTTP response containing the rendered HTML view with Content-Type `text/html` and status code 200.
     */
    public function handleGet(Request $request): Response
    {
        return new Response(
            view('ISVWithFormAndOneClickSendMergeFields::index')->render(),
            200,
            [
                'Content-Type' => 'text/html',
            ]
        );
    }

    public function handlePost(Request $request): Response
    {
        $action = $request->input('action');

        $sdk = new Sdk();
        $apiClient = $sdk->build()
            ->authenticate()
            ->getApiClient();

        switch ($action) {
            case 'prepare_dg':
                return $this->prepareDocumentGroup($request, $apiClient);
            case 'invite-status':
                return $this->getInviteStatus($request, $apiClient);
            case 'download-doc-group':
                return $this->downloadDocumentGroup($request, $apiClient);
            default:
                return response()->json(['success' => false, 'message' => 'Invalid action'], 400);
        }
    }

    /**
     * Prepare a document group from a template, merge provided customer and company names into the group's documents, and send an invite to the given email.
     *
     * @param Request $request Incoming HTTP request containing 'customer_name', 'company_name', and 'email'.
     * @param ApiClient $apiClient API client used to perform SignNow operations.
     * @return JsonResponse On success: JSON with `success: true` and `document_group_id`. On failure: JSON with `success: false` and error details (returned with a 500 status for internal failures).
     */
    private function prepareDocumentGroup(Request $request, ApiClient $apiClient): JsonResponse
    {
        $customerName = $request->input('customer_name');
        $companyName = $request->input('company_name');
        $email = $request->input('email');

        // 1. Create Document Group from Template
        $dgResponse = $this->createDocumentGroupFromTemplate($apiClient);
        if (!$dgResponse['success']) {
            return response()->json($dgResponse, 500);
        }

        $documentGroupId = $dgResponse['document_group_id'];

        // 2. Process merge fields with customer and company names
        $updateFieldsResponse = $this->processMergeFields($apiClient, $documentGroupId, $customerName, $companyName);
        if (!$updateFieldsResponse['success']) {
            return response()->json($updateFieldsResponse, 500);
        }

        // 3. Send invite to recipients
        $inviteResponse = $this->sendInvite($apiClient, $documentGroupId, $email);
        if (!$inviteResponse['success']) {
            return response()->json($inviteResponse, 500);
        }

        return response()->json([
            'success' => true,
            'document_group_id' => $documentGroupId
        ]);
    }

    private function getInviteStatus(Request $request, ApiClient $apiClient): JsonResponse
    {
        $documentGroupId = $request->input('document_group_id');
        $signers = $this->getDocumentGroupSignersStatus($apiClient, $documentGroupId);
        return response()->json($signers);
    }

    private function downloadDocumentGroup(Request $request, ApiClient $apiClient): Response
    {
        $documentGroupId = $request->input('document_group_id');

        if (!$documentGroupId) {
            return response()->json(['success' => false, 'message' => 'Document group ID is required'], 400);
        }

        $file = $this->downloadDocumentGroupFile($apiClient, $documentGroupId);

        $content = file_get_contents($file->getRealPath());
        unlink($file->getRealPath());

        return new Response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $file->getFilename() . '"'
        ]);
    }

    private function createDocumentGroupFromTemplate(ApiClient $apiClient): array
    {
        // Create document group directly from Document Group Template
        $documentGroupTemplatePost = new DocumentGroupTemplatePost(
            groupName: 'ISV Form Document Group'
        );
        $documentGroupTemplatePost->withTemplateGroupId(self::DOCUMENT_GROUP_TEMPLATE_ID);

        /** @var DocumentGroupTemplatePostResponse $response */
        $response = $apiClient->send($documentGroupTemplatePost);

        return [
            'success' => true,
            'document_group_id' => $response->getData()->getUniqueId()
        ];
    }

    /**
         * Convert merge fields in each document into permanent, non-editable text elements using the provided customer and company names.
         *
         * For each document in the group, existing non-merge fields are preserved and identified merge fields
         * (CustomerName, CustomerFN, Customer, CompanyName, Company) are replaced by positioned text elements
         * containing the corresponding provided values.
         *
         * @param \SignNow\Api\ApiClient $apiClient API client used to send document requests.
         * @param string $documentGroupId Identifier of the document group to process.
         * @param string $customerName Customer name to insert into merge fields.
         * @param string $companyName Company name to insert into merge fields.
         * @return array ['success' => true] on successful processing.
         */
    private function processMergeFields(
        ApiClient $apiClient,
        string $documentGroupId,
        string $customerName,
        string $companyName
    ): array {
        // Fetch group info to get each doc ID
        $docGroup = $this->getDocumentGroup($apiClient, $documentGroupId);

        // For each document in the group, add text elements instead of filling fields
        foreach ($docGroup->getDocuments() as $docItem) {
            $docId = $docItem->getId();
            $documentData = $this->getDocument($apiClient, $docId);

            // Create text collection with customer name and company name
            $textCollection = new TextCollection();
            $fieldCollection = new FieldCollection();

            // Get coordinates from existing fields
            $customerNameField = null;
            $customerFNField = null;
            $customerField = null;
            $companyNameField = null;
            $companyField = null;

            foreach ($documentData->getFields() as $field) {
                /** @var \SignNow\Api\Document\Response\Data\Field $field */
                $fieldName = $field->getJsonAttributes()->getName();
                if ($fieldName === 'CustomerName') {
                    $customerNameField = $field;
                } elseif ($fieldName === 'CompanyName') {
                    $companyNameField = $field;
                } elseif ($fieldName === 'Company') {
                    $companyField = $field;
                } elseif ($fieldName === 'CustomerFN') {
                    $customerFNField = $field;
                } elseif ($fieldName === 'Customer') {
                    $customerField = $field;
                } else {
                    // Create a new Field object for the request using data from response field
                    $fieldAttributes = $field->getJsonAttributes()->toArray();
                    $fieldAttributes['type'] = $field->getType();
                    $fieldAttributes['role'] = $field->getRole();

                    $requestField = \SignNow\Api\Document\Request\Data\Field::fromArray($fieldAttributes);
                    $fieldCollection->add($requestField);
                }
            }

            // Add customer name text at field coordinates if field exists
            if ($customerNameField) {
                $fieldCoords = $customerNameField->getJsonAttributes();
                $textCollection->add(new Text(
                    x: $fieldCoords->getX(),
                    y: $fieldCoords->getY(),
                    size: $fieldCoords->getSize() ?? 25,
                    width: $fieldCoords->getWidth(),
                    height: $fieldCoords->getHeight(),
                    subtype: 'text',
                    pageNumber: $fieldCoords->getPageNumber(),
                    data: $customerName,
                    font: 'Arial',
                    lineHeight: $fieldCoords->getSize() ?? 25
                ));
            }

            // Add customer name text at field coordinates if field exists
            if ($customerFNField) {
                $fieldCoords = $customerFNField->getJsonAttributes();
                $textCollection->add(new Text(
                    x: $fieldCoords->getX(),
                    y: $fieldCoords->getY(),
                    size: $fieldCoords->getSize() ?? 25,
                    width: $fieldCoords->getWidth(),
                    height: $fieldCoords->getHeight(),
                    subtype: 'text',
                    pageNumber: $fieldCoords->getPageNumber(),
                    data: $customerName,
                    font: 'Arial',
                    lineHeight: $fieldCoords->getSize() ?? 25
                ));
            }

            // Add customer name text at field coordinates if field exists
            if ($customerField) {
                $fieldCoords = $customerField->getJsonAttributes();
                $textCollection->add(new Text(
                    x: $fieldCoords->getX(),
                    y: $fieldCoords->getY(),
                    size: $fieldCoords->getSize() ?? 25,
                    width: $fieldCoords->getWidth(),
                    height: $fieldCoords->getHeight(),
                    subtype: 'text',
                    pageNumber: $fieldCoords->getPageNumber(),
                    data: $customerName,
                    font: 'Arial',
                    lineHeight: $fieldCoords->getSize() ?? 25
                ));
            }

            // Add company name text at field coordinates if field exists
            if ($companyNameField) {
                $fieldCoords = $companyNameField->getJsonAttributes();
                $textCollection->add(new Text(
                    x: $fieldCoords->getX(),
                    y: $fieldCoords->getY(),
                    size: $fieldCoords->getSize() ?? 20,
                    width: $fieldCoords->getWidth(),
                    height: $fieldCoords->getHeight(),
                    subtype: 'text',
                    pageNumber: $fieldCoords->getPageNumber(),
                    data: $companyName,
                    font: 'Arial',
                    lineHeight: $fieldCoords->getSize() ?? 20
                ));
            }

            // Add company name text at field coordinates if field exists
            if ($companyField) {
                $fieldCoords = $companyField->getJsonAttributes();
                $textCollection->add(new Text(
                    x: $fieldCoords->getX(),
                    y: $fieldCoords->getY(),
                    size: $fieldCoords->getSize() ?? 20,
                    width: $fieldCoords->getWidth(),
                    height: $fieldCoords->getHeight(),
                    subtype: 'text',
                    pageNumber: $fieldCoords->getPageNumber(),
                    data: $companyName,
                    font: 'Arial',
                    lineHeight: $fieldCoords->getSize() ?? 20
                ));
            }

            // Create DocumentPut request with empty fields and text elements
            $documentPutRequest = new DocumentPut(
                fields: $fieldCollection,
                texts: $textCollection
            );
            $documentPutRequest->withDocumentId($docId);

            $apiClient->send($documentPutRequest);
        }

        return ['success' => true];
    }

    /**
     * Sends an invitation to a single email for all documents in the specified document group.
     *
     * The method constructs invite actions (one per document) and a single invite email using
     * the first recipient role defined on the document group, then posts a group invite via the API.
     *
     * @param ApiClient $apiClient API client used to send the invite.
     * @param string $documentGroupId The ID of the document group to invite against.
     * @param string $email The recipient email address to send the invite to.
     * @return array An associative array with `success` (bool). On failure (no recipients) it also includes a `message` key explaining the error.
     */
    private function sendInvite(ApiClient $apiClient, string $documentGroupId, string $email): array
    {
        // Get document group to find documents
        $documentGroupGetResponse = $this->getDocumentGroup($apiClient, $documentGroupId);

        // Get recipients to use their roles
        $recipientsResponse = $this->getDocumentGroupRecipients($apiClient, $documentGroupId);
        $recipients = $recipientsResponse->getData()->getRecipients();

        // Check if we have recipients
        if (empty($recipients)) {
            return ['success' => false, 'message' => 'No recipients found in document group'];
        }

        // Create invite actions and emails for the recipient and documents
        $inviteActions = [];
        $inviteEmails = [];

        // Get the first (and only) recipient
        $recipient = $recipients[0];

        // Create invite email for this recipient
        $inviteEmails[] = new InviteEmail(
            email: $email,
            subject: 'Review and sign documents',
            message: 'Please review and sign the documents',
            expirationDays: 30
        );

        foreach ($documentGroupGetResponse->getDocuments() as $document) {
            $inviteActions[] = new InviteAction(
                email: $email,
                roleName: $recipient->getName(),
                action: 'sign',
                documentId: $document->getId(),
                allowReassign: '0',
                declineBySignature: '0'
            );
        }

        $inviteActionCollection = new InviteActionCollection($inviteActions);

        $inviteEmailCollection = new InviteEmailCollection($inviteEmails);

        // Create invite step
        $inviteStep = new InviteStep(
            order: 1,
            inviteActions: $inviteActionCollection,
            inviteEmails: $inviteEmailCollection
        );

        $inviteStepCollection = new InviteStepCollection([$inviteStep]);

        // Create empty collections
        $ccCollection = new CcCollection([]);

        // Create and send invite request
        $inviteRequest = new GroupInvitePost(
            inviteSteps: $inviteStepCollection,
            cc: $ccCollection,
            signAsMerged: true
        );
        $inviteRequest->withDocumentGroupId($documentGroupId);

        /** @var GroupInvitePostResponse $response */
        $apiClient->send($inviteRequest);

        return [
            'success' => true
        ];
    }

    private function getDocumentGroup(ApiClient $apiClient, string $documentGroupId): DocumentGroupGetResponse
    {
        $request = new DocumentGroupGet();
        $request->withDocumentGroupId($documentGroupId);

        return $apiClient->send($request);
    }

    private function getDocument(ApiClient $apiClient, string $documentId): DocumentGetResponse
    {
        $request = new DocumentGet();
        $request->withDocumentId($documentId);

        return $apiClient->send($request);
    }

    private function getDocumentGroupRecipients(
        ApiClient $apiClient,
        string $documentGroupId
    ): DocumentGroupRecipientsGetResponse {
        $recipientsRequest = (new DocumentGroupRecipientsGet())
            ->withDocumentGroupId($documentGroupId);

        /** @var DocumentGroupRecipientsGetResponse $response */
        $response = $apiClient->send($recipientsRequest);

        return $response;
    }

    private function getDocumentGroupSignersStatus(
        ApiClient $apiClient,
        string $documentGroupId
    ): array {
        $recipientsResponse = $this->getDocumentGroupRecipients($apiClient, $documentGroupId);
        $signers = [];

        // Get invite status for the document group
        $docGroup = $this->getDocumentGroup($apiClient, $documentGroupId);
        $inviteId = $docGroup->getInviteId();

        if (!$inviteId) {
            // If no invite exists, return basic recipient info
            foreach ($recipientsResponse->getData()->getRecipients() as $recipient) {
                $signers[] = [
                    'name' => $recipient->getName(),
                    'email' => $recipient->getEmail(),
                    'status' => 'not_invited',
                    'order' => $recipient->getOrder(),
                    'timestamp' => null
                ];
            }
            return $signers;
        }

        $inviteStatusRequest = (new GroupInviteGet())
            ->withDocumentGroupId($documentGroupId)
            ->withInviteId($inviteId);

        /** @var GroupInviteGetResponse $inviteStatusResponse */
        $inviteStatusResponse = $apiClient->send($inviteStatusRequest);

        $statuses = [];
        foreach ($inviteStatusResponse->getInvite()->getSteps() as $step) {
            /**@var \SignNow\Api\DocumentGroupInvite\Response\Data\Step $step*/
            foreach ($step->getActions() as $action) {
                /**@var \SignNow\Api\DocumentGroupInvite\Response\Data\Action $action*/
                $statuses[$action->getRoleName()] = $action->getStatus();
            }
        }

        foreach ($recipientsResponse->getData()->getRecipients() as $recipient) {
            $signers[] = [
                'name' => $recipient->getName(),
                'email' => $recipient->getEmail(),
                'status' => $statuses[$recipient->getName()] ?? 'unknown',
                'order' => $recipient->getOrder(),
                'timestamp' => null // Document Group doesn't provide individual timestamps
            ];
        }

        return $signers;
    }

    private function downloadDocumentGroupFile(
        ApiClient $apiClient,
        string $documentGroupId
    ): SplFileInfo {
        $downloadRequest = (new DownloadDocumentGroupPost(
            'merged',
            'no'
        ))->withDocumentGroupId($documentGroupId);

        /** @var DownloadDocumentGroupPostResponse $response */
        $response = $apiClient->send($downloadRequest);

        return $response->getFile();
    }
}