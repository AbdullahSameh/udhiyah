<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

enum DraftType: string
{
    case CustomerPayment = 'customer_payment';
    case Reservation = 'reservation';
    case FarmPayment = 'farm_payment';
    case OtherOutflow = 'other_outflow';
    case Transfer = 'transfer';
    case Refund = 'refund';
    case KeptAmount = 'kept_amount';
    case MoveMoney = 'move_money';
    case Allocate = 'allocate';
    case VoidAllocation = 'void_allocation';
    case Correction = 'correction';
    case Reversal = 'reversal';
    case AttachReceipt = 'attach_receipt';
    case ReservationShare = 'reservation_share';
    case ReservationDetails = 'reservation_details';
    case ReservationCancel = 'reservation_cancel';
    case CustomerCreate = 'customer_create';
    case CustomerRename = 'customer_rename';
    case CustomerAddPhone = 'customer_add_phone';
    case CustomerPrimaryPhone = 'customer_primary_phone';
    case CustomerReleasePhone = 'customer_release_phone';
    case CustomerNotes = 'customer_notes';
    case GroupCreate = 'group_create';
    case GroupAddMember = 'group_add_member';
    case GroupRemoveMember = 'group_remove_member';
    case GroupMoveMember = 'group_move_member';
    case GroupReplaceMember = 'group_replace_member';
    case GroupAssignCow = 'group_assign_cow';
    case GroupUnassignCow = 'group_unassign_cow';
    case GroupClose = 'group_close';
    case GroupReopen = 'group_reopen';
    case FarmCreate = 'farm_create';
    case FarmOrder = 'farm_order';
    case FarmOrderCount = 'farm_order_count';
    case InstallmentAdd = 'installment_add';
    case InstallmentEdit = 'installment_edit';
    case InstallmentRemove = 'installment_remove';
    case CowRegister = 'cow_register';
    case CowTag = 'cow_tag';
    case CowWeight = 'cow_weight';
    case CowRemove = 'cow_remove';
    case SellingPrice = 'selling_price';
    case SlaughterFee = 'slaughter_fee';
    case FarmPrice = 'farm_price';
}
