<?php

declare(strict_types=1);

namespace Demo\Modules\Calendar\Contracts {
    use FlexCMS\Kernel\Database\InTransactionPort;

    #[InTransactionPort('Atomic pair creation')]
    interface MeetingPairPort
    {
        public function syncPair(string $id): void;
    }

    final class LocalMeetingPairAdapter implements MeetingPairPort
    {
        #[InTransactionPort('Allowed via manifest')]
        public function syncPair(string $id): void {}

        public function unattributedMethod(): bool
        {
            return false;
        }
    }
}

namespace Demo\Modules\Billing\Contracts {
    use FlexCMS\Kernel\Database\InTransactionPort;

    final class UnlistedAttributedPort
    {
        #[InTransactionPort('Attributed but absent from allowlist')]
        public function charge(): bool
        {
            return false;
        }
    }

    final class PlainCrossModulePort
    {
        public function mutate(): bool
        {
            return false;
        }
    }
}

namespace Modules\Verticals\Sample {
    use FlexCMS\Kernel\Database\InTransactionPort;

    #[InTransactionPort('Must always be rejected for verticals')]
    final class VerticalSamplePort
    {
        #[InTransactionPort('Must always be rejected for verticals')]
        public function submit(): bool
        {
            return false;
        }
    }
}

namespace Demo\Verticals\Extra {
    use FlexCMS\Kernel\Database\InTransactionPort;

    #[InTransactionPort('Must always be rejected for verticals')]
    final class NestedVerticalPort
    {
        #[InTransactionPort('Must always be rejected for verticals')]
        public function sync(): bool
        {
            return false;
        }
    }
}
