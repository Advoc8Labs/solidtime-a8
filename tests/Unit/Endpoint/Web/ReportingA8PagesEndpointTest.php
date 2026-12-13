<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Web;

use Inertia\Testing\AssertableInertia as Assert;

class ReportingA8PagesEndpointTest extends EndpointTestAbstract
{
    public function test_department_utilization_page_renders(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'utilization:view:all',
        ]);
        $this->actingAs($data->user);

        // Act
        $response = $this->get(route('reporting.departments'));

        // Assert
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('ReportingDepartmentUtilization')
        );
    }

    public function test_plan_vs_actual_page_renders(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'plan-vs-actual:view',
        ]);
        $this->actingAs($data->user);

        // Act
        $response = $this->get(route('reporting.plan-vs-actual'));

        // Assert
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('ReportingPlanVsActual')
        );
    }

    public function test_pages_redirect_guests_to_the_login(): void
    {
        // Act
        $departments = $this->get('/reporting/departments');
        $planVsActual = $this->get('/reporting/plan-vs-actual');

        // Assert
        $departments->assertRedirect(route('login'));
        $planVsActual->assertRedirect(route('login'));
    }
}
