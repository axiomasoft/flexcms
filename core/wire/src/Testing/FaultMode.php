<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Testing;

enum FaultMode: string
{
    case Timeout = 'timeout';
    case CommandInProgress = '409_in_progress';
    case Unavailable = '503_unavailable';
    case InvalidSignature = 'invalid_signature';
    case Replay = 'replay_true';
    case EpochDrift = 'epoch_drift';
}
