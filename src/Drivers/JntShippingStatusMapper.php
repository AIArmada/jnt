<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Drivers;

use AIArmada\Jnt\Enums\ScanTypeCode;
use AIArmada\Shipping\Contracts\StatusMapperInterface;
use AIArmada\Shipping\Data\TrackingStatus as NormalizedTrackingStatus;

if (! \interface_exists(StatusMapperInterface::class)) {
    return;
}

final class JntShippingStatusMapper implements StatusMapperInterface
{
    public function getCarrierCode(): string
    {
        return 'jnt';
    }

    public function map(string $carrierEventCode): NormalizedTrackingStatus
    {
        $scanType = ScanTypeCode::tryFrom($carrierEventCode);

        if ($scanType === null) {
            return NormalizedTrackingStatus::OnHold;
        }

        return $this->mapScanTypeToNormalized($scanType);
    }

    private function mapScanTypeToNormalized(ScanTypeCode $scanType): NormalizedTrackingStatus
    {
        return match ($scanType) {
            ScanTypeCode::PARCEL_PICKUP,
            ScanTypeCode::PICKED_UP_FROM_CARGO => NormalizedTrackingStatus::PickedUp,

            ScanTypeCode::PACKAGE_INBOUND,
            ScanTypeCode::CENTER_INBOUND,
            ScanTypeCode::DELIVERED_TO_HUB,
            ScanTypeCode::ARRIVAL => NormalizedTrackingStatus::ArrivedAtFacility,

            ScanTypeCode::OUTBOUND_SCAN => NormalizedTrackingStatus::DepartedFacility,
            ScanTypeCode::CUSTOMS_CLEARANCE_IN_PROCESS => NormalizedTrackingStatus::InCustoms,
            ScanTypeCode::CUSTOMS_CLEARANCE => NormalizedTrackingStatus::CustomsCleared,

            ScanTypeCode::DELIVERY_SCAN => NormalizedTrackingStatus::OutForDelivery,

            ScanTypeCode::PARCEL_SIGNED => NormalizedTrackingStatus::SignedFor,
            ScanTypeCode::COLLECTED,
            ScanTypeCode::COLLECTED_ALT => NormalizedTrackingStatus::Delivered,

            ScanTypeCode::RETURN_SCAN => NormalizedTrackingStatus::ReturnToSender,
            ScanTypeCode::RETURN_SIGN => NormalizedTrackingStatus::ReturnDelivered,

            ScanTypeCode::PROBLEMATIC_SCANNING,
            ScanTypeCode::REJECT_PARCEL => NormalizedTrackingStatus::OnHold,
            ScanTypeCode::DAMAGE_PARCEL => NormalizedTrackingStatus::Damaged,
            ScanTypeCode::LOST_PARCEL => NormalizedTrackingStatus::Lost,
            ScanTypeCode::DISPOSE_PARCEL,
            ScanTypeCode::CUSTOMS_CONFISCATED,
            ScanTypeCode::EXCEED_LIFE_CYCLE,
            ScanTypeCode::CROSSBORDER_DISPOSE => NormalizedTrackingStatus::OnHold,
        };
    }
}
