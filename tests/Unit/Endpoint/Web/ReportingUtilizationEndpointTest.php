<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Web;

use Inertia\Testing\AssertableInertia as Assert;

class ReportingUtilizationEndpointTest extends EndpointTestAbstract
{
    public function test_utilization_report_page_renders_for_a_member_who_can_view_all(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'utilization:view:all',
            'utilization:view:own',
        ]);
        $this->actingAs($data->user);

        // Act
        $response = $this->get(route('reporting.utilization'));

        // Assert
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('ReportingUtilization')
        );
    }

    public function test_utilization_report_page_renders_for_a_member_who_can_only_view_their_own_row(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'utilization:view:own',
        ]);
        $this->actingAs($data->user);

        // Act
        $response = $this->get('/reporting/utilization');

        // Assert
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('ReportingUtilization')
        );
    }

    public function test_utilization_report_page_redirects_guests_to_the_login(): void
    {
        // Act
        $response = $this->get('/reporting/utilization');

        // Assert
        $response->assertRedirect(route('login'));
    }
}
