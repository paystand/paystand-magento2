<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Test\Unit\Controller\Adminhtml\Order;

use Magento\Backend\Model\View\Result\Redirect;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use PayStand\PayStandMagento\Controller\Adminhtml\Order\Refresh;
use PayStand\PayStandMagento\Helper\PaystandApi;
use PayStand\PayStandMagento\Helper\PreauthStore;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Admin refresh reads the hold from Paystand and stores it on the order only on success.
 */
class RefreshTest extends TestCase
{
    private const ORDER_ID = 42;
    private const PREAUTH_ID = 'pa0123456789abcdefgh';
    private const STORE_ID = 3;

    /** @var Refresh */
    private $controller;

    /** @var PaystandApi|MockObject */
    private $api;

    /** @var PreauthStore|MockObject */
    private $store;

    /** @var ManagerInterface|MockObject */
    private $messages;

    /** @var DataObject */
    private $order;

    protected function setUp(): void
    {
        $this->order = new DataObject([
            'id' => self::ORDER_ID,
            'store_id' => self::STORE_ID,
            'paystand_preauth_id' => self::PREAUTH_ID
        ]);
        $this->api = $this->createMock(PaystandApi::class);
        $this->store = $this->createMock(PreauthStore::class);
        $this->messages = $this->getMockForAbstractClass(ManagerInterface::class);

        $orders = $this->getMockForAbstractClass(OrderRepositoryInterface::class);
        $orders->method('get')->willReturn($this->order);

        $this->controller = $this->getMockBuilder(Refresh::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $this->set('orderRepository', $orders);
        $this->set('api', $this->api);
        $this->set('preauthStore', $this->store);
        $this->set('messageManager', $this->messages);
        $this->set('resultRedirectFactory', $this->redirectFactory());
        $this->set('_request', $this->request());
    }

    public function testRefreshNeedsTheCaptureRight(): void
    {
        $this->assertSame('Magento_Sales::capture', Refresh::ADMIN_RESOURCE);
    }

    public function testHoldIsReadWithTheOrderStore(): void
    {
        $this->api->expects($this->once())
            ->method('get')
            ->with('/preAuths/' . self::PREAUTH_ID, self::STORE_ID)
            ->willReturn(['ok' => false, 'body' => [], 'error' => 'Not found']);

        $this->controller->execute();
    }

    public function testReadHoldIsStoredOnTheOrder(): void
    {
        $record = ['id' => self::PREAUTH_ID, 'status' => 'authorized'];
        $this->api->method('get')->willReturn(['ok' => true, 'body' => $record, 'error' => '']);
        $this->store->expects($this->once())->method('applyRecord')->with($this->order, $record);

        $this->controller->execute();
    }

    public function testFailedReadLeavesTheOrderUnchanged(): void
    {
        $this->api->method('get')->willReturn(['ok' => false, 'body' => [], 'error' => 'Not found']);
        $this->store->expects($this->never())->method('persistOrder');

        $this->controller->execute();
    }

    public function testFailedReadIsShownInAdmin(): void
    {
        $this->api->method('get')->willReturn(['ok' => false, 'body' => [], 'error' => 'Not found']);
        $this->messages->expects($this->once())->method('addErrorMessage')->with('Not found');

        $this->controller->execute();
    }

    public function testOrderWithoutAHoldIsNotRead(): void
    {
        $this->order->unsetData('paystand_preauth_id');
        $this->api->expects($this->never())->method('get');

        $this->controller->execute();
    }

    private function redirectFactory(): RedirectFactory
    {
        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();

        $factory = $this->createMock(RedirectFactory::class);
        $factory->method('create')->willReturn($redirect);

        return $factory;
    }

    private function request(): RequestInterface
    {
        $request = $this->getMockForAbstractClass(RequestInterface::class);
        $request->method('getParam')->with('order_id')->willReturn((string) self::ORDER_ID);

        return $request;
    }

    private function set(string $name, $value): void
    {
        $class = new \ReflectionClass($this->controller);
        while ($class) {
            if ($class->hasProperty($name)) {
                $prop = $class->getProperty($name);
                $prop->setAccessible(true);
                $prop->setValue($this->controller, $value);
                return;
            }
            $class = $class->getParentClass() ?: null;
        }
        $this->fail('No property ' . $name);
    }
}
