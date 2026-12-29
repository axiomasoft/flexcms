<?php

declare(strict_types=1);

namespace Packman\Doctor;

use Packman\Attributes\Api;
use Packman\Doctor\Contracts\DoctorRegistryContract;
use Packman\Doctor\Contracts\DoctorRunner;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorReport;
use Packman\Doctor\Internal\DoctorReportBuilder;

/**
 * Pure-PHP diagnostic runner facade executing registered checks into an immutable {@see DoctorReport}.
 */
#[Api(since: '1.1')]
final readonly class Doctor implements DoctorRunner
{
    private DoctorReportBuilder $builder;

    public function __construct(private DoctorRegistryContract $registry)
    {
        $this->builder = new DoctorReportBuilder($this->registry);
    }

    public function registry(): DoctorRegistryContract
    {
        return $this->registry;
    }

    /**
     * @param  list<string>  $prefixes  empty selects every registered check
     */
    public function run(DoctorContext $context, array $prefixes = [], bool $exposeMessages = false): DoctorReport
    {
        return $this->builder->build($context, $prefixes, $exposeMessages);
    }
}
