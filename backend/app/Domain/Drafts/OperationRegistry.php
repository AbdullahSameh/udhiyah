<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Drafts\Operations\AllocateOperation;
use App\Domain\Drafts\Operations\AttachReceiptOperation;
use App\Domain\Drafts\Operations\CorrectionOperation;
use App\Domain\Drafts\Operations\CowRegisterOperation;
use App\Domain\Drafts\Operations\CowRemoveOperation;
use App\Domain\Drafts\Operations\CowTagOperation;
use App\Domain\Drafts\Operations\CowWeightOperation;
use App\Domain\Drafts\Operations\CustomerAddPhoneOperation;
use App\Domain\Drafts\Operations\CustomerCreateOperation;
use App\Domain\Drafts\Operations\CustomerNotesOperation;
use App\Domain\Drafts\Operations\CustomerPaymentOperation;
use App\Domain\Drafts\Operations\CustomerPrimaryPhoneOperation;
use App\Domain\Drafts\Operations\CustomerReleasePhoneOperation;
use App\Domain\Drafts\Operations\CustomerRenameOperation;
use App\Domain\Drafts\Operations\FarmCreateOperation;
use App\Domain\Drafts\Operations\FarmOrderCountOperation;
use App\Domain\Drafts\Operations\FarmOrderOperation;
use App\Domain\Drafts\Operations\FarmPaymentOperation;
use App\Domain\Drafts\Operations\FarmPriceOperation;
use App\Domain\Drafts\Operations\GroupAddMemberOperation;
use App\Domain\Drafts\Operations\GroupAssignCowOperation;
use App\Domain\Drafts\Operations\GroupCloseOperation;
use App\Domain\Drafts\Operations\GroupCreateOperation;
use App\Domain\Drafts\Operations\GroupMoveMemberOperation;
use App\Domain\Drafts\Operations\GroupRemoveMemberOperation;
use App\Domain\Drafts\Operations\GroupReopenOperation;
use App\Domain\Drafts\Operations\GroupReplaceMemberOperation;
use App\Domain\Drafts\Operations\GroupUnassignCowOperation;
use App\Domain\Drafts\Operations\InstallmentAddOperation;
use App\Domain\Drafts\Operations\InstallmentEditOperation;
use App\Domain\Drafts\Operations\InstallmentRemoveOperation;
use App\Domain\Drafts\Operations\KeptAmountOperation;
use App\Domain\Drafts\Operations\MoveMoneyOperation;
use App\Domain\Drafts\Operations\OtherOutflowOperation;
use App\Domain\Drafts\Operations\RefundOperation;
use App\Domain\Drafts\Operations\ReservationCancelOperation;
use App\Domain\Drafts\Operations\ReservationDetailsOperation;
use App\Domain\Drafts\Operations\ReservationOperation;
use App\Domain\Drafts\Operations\ReservationShareOperation;
use App\Domain\Drafts\Operations\ReversalOperation;
use App\Domain\Drafts\Operations\SellingPriceOperation;
use App\Domain\Drafts\Operations\SlaughterFeeOperation;
use App\Domain\Drafts\Operations\TransferOperation;
use App\Domain\Drafts\Operations\VoidAllocationOperation;

/** Which class knows the questions of an operation and how to save it. */
final class OperationRegistry
{
    public function for(DraftType $type): DraftOperation
    {
        return app(match ($type) {
            DraftType::CustomerPayment => CustomerPaymentOperation::class,
            DraftType::Reservation => ReservationOperation::class,
            DraftType::FarmPayment => FarmPaymentOperation::class,
            DraftType::OtherOutflow => OtherOutflowOperation::class,
            DraftType::Transfer => TransferOperation::class,
            DraftType::Refund => RefundOperation::class,
            DraftType::KeptAmount => KeptAmountOperation::class,
            DraftType::MoveMoney => MoveMoneyOperation::class,
            DraftType::Allocate => AllocateOperation::class,
            DraftType::VoidAllocation => VoidAllocationOperation::class,
            DraftType::Correction => CorrectionOperation::class,
            DraftType::Reversal => ReversalOperation::class,
            DraftType::AttachReceipt => AttachReceiptOperation::class,
            DraftType::ReservationShare => ReservationShareOperation::class,
            DraftType::ReservationDetails => ReservationDetailsOperation::class,
            DraftType::ReservationCancel => ReservationCancelOperation::class,
            DraftType::CustomerCreate => CustomerCreateOperation::class,
            DraftType::CustomerRename => CustomerRenameOperation::class,
            DraftType::CustomerAddPhone => CustomerAddPhoneOperation::class,
            DraftType::CustomerPrimaryPhone => CustomerPrimaryPhoneOperation::class,
            DraftType::CustomerReleasePhone => CustomerReleasePhoneOperation::class,
            DraftType::CustomerNotes => CustomerNotesOperation::class,
            DraftType::GroupCreate => GroupCreateOperation::class,
            DraftType::GroupAddMember => GroupAddMemberOperation::class,
            DraftType::GroupRemoveMember => GroupRemoveMemberOperation::class,
            DraftType::GroupMoveMember => GroupMoveMemberOperation::class,
            DraftType::GroupReplaceMember => GroupReplaceMemberOperation::class,
            DraftType::GroupAssignCow => GroupAssignCowOperation::class,
            DraftType::GroupUnassignCow => GroupUnassignCowOperation::class,
            DraftType::GroupClose => GroupCloseOperation::class,
            DraftType::GroupReopen => GroupReopenOperation::class,
            DraftType::FarmCreate => FarmCreateOperation::class,
            DraftType::FarmOrder => FarmOrderOperation::class,
            DraftType::FarmOrderCount => FarmOrderCountOperation::class,
            DraftType::InstallmentAdd => InstallmentAddOperation::class,
            DraftType::InstallmentEdit => InstallmentEditOperation::class,
            DraftType::InstallmentRemove => InstallmentRemoveOperation::class,
            DraftType::CowRegister => CowRegisterOperation::class,
            DraftType::CowTag => CowTagOperation::class,
            DraftType::CowWeight => CowWeightOperation::class,
            DraftType::CowRemove => CowRemoveOperation::class,
            DraftType::SellingPrice => SellingPriceOperation::class,
            DraftType::SlaughterFee => SlaughterFeeOperation::class,
            DraftType::FarmPrice => FarmPriceOperation::class,
        });
    }
}
