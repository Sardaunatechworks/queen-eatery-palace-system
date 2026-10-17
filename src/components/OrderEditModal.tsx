import React, { useState, useEffect, useMemo } from 'react';
import { motion, AnimatePresence } from 'framer-motion';
import {
  X,
  Plus,
  Minus,
  Trash2,
  AlertCircle,
  Save,
  ShoppingBag,
  User,
  Phone,
  FileText,
  Search,
  CheckCircle2,
  ArrowRight,
  TrendingUp,
  TrendingDown,
  Info
} from 'lucide-react';
import { formatNaira } from '../utils/format';
import { getOrder, editOrder, EditOrderPayload } from '../services/orderService';
import { getMenuItems } from '../services/menuService';
import type { Order, MenuItem } from '../types';

interface OrderEditModalProps {
  isOpen: boolean;
  onClose: () => void;
  order: Order | null;
  onOrderUpdated: (updatedOrder: Order) => void;
}

interface EditableItem {
  id?: number;
  menu_item_id?: number | null;
  item_name: string;
  quantity: number;
  unit_price: number;
  requires_packaging: boolean;
  notes?: string;
}

export const OrderEditModal: React.FC<OrderEditModalProps> = ({
  isOpen,
  onClose,
  order,
  onOrderUpdated,
}) => {
  const [submitting, setSubmitting] = useState(false);
  const [loadingInitial, setLoadingInitial] = useState(false);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);

  // Form states
  const [items, setItems] = useState<EditableItem[]>([]);
  const [customerName, setCustomerName] = useState('');
  const [customerPhone, setCustomerPhone] = useState('');
  const [orderType, setOrderType] = useState<'pickup' | 'delivery' | 'walk_in'>('pickup');
  const [deliveryAddress, setDeliveryAddress] = useState('');
  const [notes, setNotes] = useState('');
  const [editReason, setEditReason] = useState('');
  const [explicitPackagingQty, setExplicitPackagingQty] = useState<number | null>(null);

  // Available catalog items for adding
  const [catalogItems, setCatalogItems] = useState<MenuItem[]>([]);
  const [selectedCatalogId, setSelectedCatalogId] = useState<string>('');
  const [catalogSearch, setCatalogSearch] = useState('');

  // 1. Fetch available catalog items once
  useEffect(() => {
    if (isOpen) {
      getMenuItems({ per_page: 200 })
        .then((res) => {
          setCatalogItems(res.items || []);
        })
        .catch((err) => {
          console.warn('Failed to load catalog items for order edit:', err);
        });
    }
  }, [isOpen]);

  // 2. Initialize modal with order data (loading full order if items are missing)
  useEffect(() => {
    if (!isOpen || !order) return;

    setErrorMsg(null);
    setEditReason('');

    const populateFromOrder = (ord: any) => {
      setCustomerName(ord.customerName || ord.customer_name || '');
      setCustomerPhone(ord.customerPhone || ord.customer_phone || '');
      setOrderType(
        ord.order_type === 'delivery' || ord.deliveryType === 'delivery'
          ? 'delivery'
          : ord.order_type === 'walk_in' || ord.deliveryType === 'walk_in'
          ? 'walk_in'
          : 'pickup'
      );
      setDeliveryAddress(ord.address || ord.delivery_address || '');
      setNotes(ord.notes || '');
      setExplicitPackagingQty(
        ord.packaging_quantity !== undefined ? Number(ord.packaging_quantity) : null
      );

      const rawItems = ord.items || [];
      const mappedItems: EditableItem[] = rawItems.map((i: any) => ({
        id: i.id ? Number(i.id) : undefined,
        menu_item_id: i.menu_item_id ? Number(i.menu_item_id) : (i.id ? Number(i.id) : null),
        item_name: i.item_name || i.name || 'Menu Item',
        quantity: Math.max(1, Number(i.quantity || 1)),
        unit_price: Number(i.unit_price ?? i.price ?? 0),
        requires_packaging: i.requires_packaging !== false,
        notes: i.notes || i.special_instructions || '',
      }));
      setItems(mappedItems);
    };

    if (order.items && order.items.length > 0) {
      populateFromOrder(order);
    } else {
      setLoadingInitial(true);
      getOrder(Number(order.id))
        .then((fullOrder) => {
          populateFromOrder(fullOrder || order);
        })
        .catch((err) => {
          console.error('Failed to load full order for editing:', err);
          populateFromOrder(order);
        })
        .finally(() => {
          setLoadingInitial(false);
        });
    }
  }, [isOpen, order]);

  // 3. Computed packaging calculations
  const packagingUnitPrice = useMemo(() => {
    return Number(order?.packaging_unit_price || 300);
  }, [order]);

  const defaultPackagingCount = useMemo(() => {
    // Takeaway & delivery orders charge packaging for items that require packaging
    if (orderType === 'walk_in') return 0;
    return items.reduce((sum, item) => (item.requires_packaging ? sum + item.quantity : sum), 0);
  }, [items, orderType]);

  const activePackagingCount = explicitPackagingQty !== null ? explicitPackagingQty : defaultPackagingCount;
  const calculatedPackagingFee = activePackagingCount * packagingUnitPrice;

  // 4. Computed totals & Live Price Comparison
  const foodSubtotal = useMemo(() => {
    return items.reduce((sum, item) => sum + item.quantity * item.unit_price, 0);
  }, [items]);

  const deliveryFee = useMemo(() => {
    return orderType === 'delivery' ? Number(order?.delivery_fee || 0) : 0;
  }, [orderType, order]);

  const discountAmount = useMemo(() => {
    return Number(order?.discount_amount || 0);
  }, [order]);

  const newGrandTotal = useMemo(() => {
    return Math.max(0, foodSubtotal + calculatedPackagingFee + deliveryFee - discountAmount);
  }, [foodSubtotal, calculatedPackagingFee, deliveryFee, discountAmount]);

  const previousTotal = useMemo(() => {
    return Number(order?.total ?? order?.total_amount ?? 0);
  }, [order]);

  const priceDiff = useMemo(() => {
    return Math.round((newGrandTotal - previousTotal) * 100) / 100;
  }, [newGrandTotal, previousTotal]);

  // 5. Item mutation handlers
  const handleQuantityChange = (index: number, newQty: number) => {
    if (newQty < 1) return;
    setItems((prev) => {
      const copy = [...prev];
      copy[index] = { ...copy[index], quantity: newQty };
      return copy;
    });
  };

  const handleRemoveItem = (index: number) => {
    if (items.length <= 1) {
      setErrorMsg('An order must have at least one line item. Cannot remove the last item.');
      return;
    }
    setErrorMsg(null);
    setItems((prev) => prev.filter((_, i) => i !== index));
  };

  const handleItemNoteChange = (index: number, note: string) => {
    setItems((prev) => {
      const copy = [...prev];
      copy[index] = { ...copy[index], notes: note };
      return copy;
    });
  };

  const handleAddItemFromCatalog = () => {
    if (!selectedCatalogId) return;
    const found = catalogItems.find((c) => String(c.id) === selectedCatalogId);
    if (!found) return;

    // Check if already in items list; if so, bump quantity
    const existingIndex = items.findIndex((i) => i.menu_item_id === found.id);
    if (existingIndex >= 0) {
      handleQuantityChange(existingIndex, items[existingIndex].quantity + 1);
    } else {
      setItems((prev) => [
        ...prev,
        {
          menu_item_id: found.id,
          item_name: found.name,
          quantity: 1,
          unit_price: Number(found.price),
          requires_packaging: found.requires_packaging !== false,
          notes: '',
        },
      ]);
    }
    setSelectedCatalogId('');
    setCatalogSearch('');
    setErrorMsg(null);
  };

  // 6. Submit form
  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!order) return;

    if (!editReason.trim()) {
      setErrorMsg('Please specify a reason for editing this order (required for audit compliance).');
      return;
    }

    if (items.length === 0) {
      setErrorMsg('The order must contain at least one item.');
      return;
    }

    setErrorMsg(null);
    setSubmitting(true);

    try {
      const payload: EditOrderPayload = {
        items: items.map((i) => ({
          menu_item_id: i.menu_item_id,
          item_name: i.item_name,
          quantity: i.quantity,
          unit_price: i.unit_price,
          notes: i.notes?.trim() || undefined,
        })),
        customer_name: customerName.trim() || undefined,
        customer_phone: customerPhone.trim() || undefined,
        order_type: orderType,
        delivery_address: orderType === 'delivery' ? deliveryAddress.trim() || undefined : undefined,
        notes: notes.trim() || undefined,
        edit_reason: editReason.trim(),
        packaging_quantity: activePackagingCount,
      };

      const res = await editOrder(Number(order.id), payload);

      if (res.success && res.data) {
        onOrderUpdated(res.data.order || { ...order, ...res.data });
        onClose();
      } else {
        setErrorMsg(res.message || 'Failed to update order');
      }
    } catch (err: any) {
      setErrorMsg(err.message || 'Error occurred while saving edited order');
    } finally {
      setSubmitting(false);
    }
  };

  if (!isOpen || !order) return null;

  const displayOrderNumber =
    order.order_number || order.orderId || `#${String(order.id).slice(0, 8)}`;
  const cashierDisplay = order.cashier_name || 'Cashier Register';

  // Filtered catalog options
  const filteredCatalog = catalogItems.filter((c) =>
    c.name.toLowerCase().includes(catalogSearch.toLowerCase())
  );

  return (
    <AnimatePresence>
      <div className="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
        {/* Backdrop */}
        <motion.div
          initial={{ opacity: 0 }}
          animate={{ opacity: 1 }}
          exit={{ opacity: 0 }}
          onClick={onClose}
          className="fixed inset-0 bg-stone-900/60 backdrop-blur-xs"
        />

        {/* Modal Dialog */}
        <motion.div
          initial={{ opacity: 0, scale: 0.96, y: 12 }}
          animate={{ opacity: 1, scale: 1, y: 0 }}
          exit={{ opacity: 0, scale: 0.96, y: 12 }}
          transition={{ type: 'spring', damping: 26, stiffness: 320 }}
          className="relative w-full max-w-3xl bg-white rounded-2xl shadow-2xl border border-stone-200 overflow-hidden z-10 my-8 flex flex-col max-h-[92vh]"
        >
          {/* Header */}
          <div className="px-5 py-4 border-b border-stone-200 bg-stone-50 flex items-center justify-between shrink-0">
            <div className="flex items-center gap-3">
              <div className="w-10 h-10 rounded-xl bg-[#8B1A1A]/10 text-[#8B1A1A] flex items-center justify-center">
                <ShoppingBag size={20} />
              </div>
              <div>
                <div className="flex items-center gap-2">
                  <h2 className="text-base font-bold text-stone-900">
                    Edit Order {displayOrderNumber}
                  </h2>
                  <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-[#8B1A1A] text-white">
                    Admin Access
                  </span>
                </div>
                <p className="text-xs text-stone-500">
                  Placed by <span className="font-semibold text-stone-700">{cashierDisplay}</span> • Updates cashier records & receipt printout
                </p>
              </div>
            </div>
            <button
              type="button"
              onClick={onClose}
              className="p-1.5 text-stone-400 hover:text-stone-700 hover:bg-stone-200/60 rounded-lg transition-colors"
            >
              <X size={18} />
            </button>
          </div>

          {/* Body Content */}
          <form onSubmit={handleSubmit} className="overflow-y-auto p-5 space-y-6 flex-1 text-xs">
            {errorMsg && (
              <div className="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 flex items-start gap-2.5">
                <AlertCircle size={16} className="shrink-0 mt-0.5" />
                <span className="font-medium">{errorMsg}</span>
              </div>
            )}

            {/* Line Items Editor */}
            <div className="space-y-3">
              <div className="flex items-center justify-between">
                <h3 className="font-bold text-stone-900 text-sm flex items-center gap-1.5">
                  <span>Order Items</span>
                  <span className="px-2 py-0.5 bg-stone-100 text-stone-600 rounded-full text-[11px] font-semibold">
                    {items.length} {items.length === 1 ? 'item' : 'items'}
                  </span>
                </h3>
                <span className="text-[11px] text-stone-400">Inventory automatically adjusted</span>
              </div>

              {loadingInitial ? (
                <div className="h-28 flex items-center justify-center text-stone-400">
                  <div className="w-5 h-5 border-2 border-[#8B1A1A] border-t-transparent rounded-full animate-spin mr-2" />
                  Loading items...
                </div>
              ) : (
                <div className="border border-stone-200 rounded-xl overflow-hidden divide-y divide-stone-100 bg-stone-50/50">
                  {items.map((item, idx) => {
                    const lineSubtotal = item.quantity * item.unit_price;
                    return (
                      <div
                        key={`${item.menu_item_id || 'item'}-${idx}`}
                        className="p-3 bg-white hover:bg-stone-50/80 transition-colors flex flex-col sm:flex-row sm:items-center justify-between gap-3"
                      >
                        <div className="flex-1 min-w-0">
                          <div className="flex items-center gap-2">
                            <span className="font-bold text-stone-900 text-xs truncate">
                              {item.item_name}
                            </span>
                            <span className="text-[10px] text-stone-400 font-mono">
                              @{formatNaira(item.unit_price)}
                            </span>
                          </div>
                          <input
                            type="text"
                            placeholder="Add item note (e.g. extra spicy)..."
                            value={item.notes || ''}
                            onChange={(e) => handleItemNoteChange(idx, e.target.value)}
                            className="mt-1 w-full text-[11px] text-stone-600 border border-stone-200 rounded-md px-2 py-0.5 bg-stone-50/50 focus:bg-white focus:outline-none focus:border-[#8B1A1A]"
                          />
                        </div>

                        {/* Stepper + Subtotal + Remove */}
                        <div className="flex items-center gap-3 shrink-0 self-end sm:self-center">
                          {/* Stepper */}
                          <div className="flex items-center border border-stone-300 rounded-lg bg-stone-50 overflow-hidden">
                            <button
                              type="button"
                              onClick={() => handleQuantityChange(idx, item.quantity - 1)}
                              disabled={item.quantity <= 1}
                              className="p-1 px-2 text-stone-600 hover:bg-stone-200 disabled:opacity-40 transition-colors"
                              title="Decrease"
                            >
                              <Minus size={13} />
                            </button>
                            <span className="px-2.5 font-bold font-mono text-stone-900 text-xs">
                              {item.quantity}
                            </span>
                            <button
                              type="button"
                              onClick={() => handleQuantityChange(idx, item.quantity + 1)}
                              className="p-1 px-2 text-stone-600 hover:bg-stone-200 transition-colors"
                              title="Increase"
                            >
                              <Plus size={13} />
                            </button>
                          </div>

                          {/* Line Subtotal */}
                          <div className="w-20 text-right font-bold font-mono text-stone-900 text-xs">
                            {formatNaira(lineSubtotal)}
                          </div>

                          {/* Delete Item */}
                          <button
                            type="button"
                            onClick={() => handleRemoveItem(idx)}
                            className="p-1.5 text-stone-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors"
                            title="Remove item"
                          >
                            <Trash2 size={14} />
                          </button>
                        </div>
                      </div>
                    );
                  })}
                </div>
              )}

              {/* Add New Item Selector */}
              <div className="pt-1 flex flex-col sm:flex-row items-stretch sm:items-center gap-2">
                <div className="relative flex-1">
                  <select
                    value={selectedCatalogId}
                    onChange={(e) => setSelectedCatalogId(e.target.value)}
                    className="w-full text-xs border border-stone-300 rounded-lg px-3 py-2 bg-white text-stone-800 focus:outline-none focus:border-[#8B1A1A]"
                  >
                    <option value="">-- Select an item from catalog to add --</option>
                    {filteredCatalog.map((catItem) => (
                      <option key={catItem.id} value={catItem.id}>
                        {catItem.name} • {formatNaira(catItem.price)}
                        {catItem.track_inventory ? ` (${catItem.quantity_available} in stock)` : ''}
                      </option>
                    ))}
                  </select>
                </div>
                <button
                  type="button"
                  onClick={handleAddItemFromCatalog}
                  disabled={!selectedCatalogId}
                  className="inline-flex items-center justify-center gap-1.5 px-4 py-2 bg-stone-900 hover:bg-stone-800 disabled:opacity-40 text-white font-semibold rounded-lg text-xs transition-colors shrink-0"
                >
                  <Plus size={14} />
                  <span>Add Item</span>
                </button>
              </div>
            </div>

            {/* Customer & Delivery Details */}
            <div className="border-t border-stone-200 pt-4 space-y-4">
              <h3 className="font-bold text-stone-900 text-sm">Customer & Fulfillment</h3>
              <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label className="block text-[11px] font-semibold text-stone-600 mb-1">
                    Customer Name
                  </label>
                  <input
                    type="text"
                    value={customerName}
                    onChange={(e) => setCustomerName(e.target.value)}
                    className="w-full border border-stone-300 rounded-lg px-2.5 py-1.5 text-xs text-stone-900 focus:outline-none focus:border-[#8B1A1A]"
                    placeholder="Counter Customer"
                  />
                </div>
                <div>
                  <label className="block text-[11px] font-semibold text-stone-600 mb-1">
                    Phone Number
                  </label>
                  <input
                    type="text"
                    value={customerPhone}
                    onChange={(e) => setCustomerPhone(e.target.value)}
                    className="w-full border border-stone-300 rounded-lg px-2.5 py-1.5 text-xs text-stone-900 focus:outline-none focus:border-[#8B1A1A]"
                    placeholder="080..."
                  />
                </div>
                <div>
                  <label className="block text-[11px] font-semibold text-stone-600 mb-1">
                    Order Type
                  </label>
                  <select
                    value={orderType}
                    onChange={(e) => setOrderType(e.target.value as any)}
                    className="w-full border border-stone-300 rounded-lg px-2.5 py-1.5 text-xs text-stone-900 bg-white focus:outline-none focus:border-[#8B1A1A]"
                  >
                    <option value="pickup">Takeaway / Pickup</option>
                    <option value="walk_in">Dine-in / Walk-in</option>
                    <option value="delivery">Home / Office Delivery</option>
                  </select>
                </div>
              </div>

              {orderType === 'delivery' && (
                <div>
                  <label className="block text-[11px] font-semibold text-stone-600 mb-1">
                    Delivery Address
                  </label>
                  <input
                    type="text"
                    value={deliveryAddress}
                    onChange={(e) => setDeliveryAddress(e.target.value)}
                    className="w-full border border-stone-300 rounded-lg px-2.5 py-1.5 text-xs text-stone-900 focus:outline-none focus:border-[#8B1A1A]"
                    placeholder="Enter complete street and landmark address"
                  />
                </div>
              )}

              {/* Packaging Fee Override */}
              <div className="p-3 bg-stone-50 rounded-xl border border-stone-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                  <div className="font-bold text-stone-900 text-xs">Takeaway Packaging Packs</div>
                  <div className="text-[11px] text-stone-500">
                    {orderType === 'walk_in'
                      ? 'Dine-in orders do not incur packaging fees by default.'
                      : `Charged at ${formatNaira(packagingUnitPrice)} per container.`}
                  </div>
                </div>
                <div className="flex items-center gap-2">
                  <span className="text-[11px] text-stone-600 font-medium">Containers:</span>
                  <input
                    type="number"
                    min="0"
                    max="50"
                    value={activePackagingCount}
                    onChange={(e) => setExplicitPackagingQty(Math.max(0, parseInt(e.target.value) || 0))}
                    className="w-16 border border-stone-300 rounded-lg px-2 py-1 text-xs text-center font-bold font-mono focus:outline-none focus:border-[#8B1A1A]"
                  />
                  <span className="text-xs font-bold text-stone-800 font-mono">
                    = {formatNaira(calculatedPackagingFee)}
                  </span>
                </div>
              </div>
            </div>

            {/* Mandatory Reason for Edit */}
            <div className="border-t border-stone-200 pt-4 space-y-2">
              <label className="block font-bold text-stone-900 text-xs">
                Reason for Edit <span className="text-red-600">*</span>
              </label>
              <input
                type="text"
                required
                value={editReason}
                onChange={(e) => setEditReason(e.target.value)}
                placeholder="e.g., Customer requested extra plate, Cashier entered wrong item at register"
                className="w-full border border-stone-300 rounded-lg px-3 py-2 text-xs text-stone-900 focus:outline-none focus:border-[#8B1A1A] placeholder:text-stone-400"
              />
              <p className="text-[11px] text-stone-400">
                This note will be logged in the audit trail and printed on the cashier's amended receipt.
              </p>
            </div>

            {/* Live Financial Reconciliation Summary */}
            <div className="p-4 rounded-xl bg-stone-900 text-white space-y-3">
              <div className="flex items-center justify-between text-xs text-stone-300">
                <span>Food Subtotal:</span>
                <span className="font-mono font-semibold">{formatNaira(foodSubtotal)}</span>
              </div>

              {calculatedPackagingFee > 0 && (
                <div className="flex items-center justify-between text-xs text-stone-300">
                  <span>Takeaway Packaging ({activePackagingCount} packs):</span>
                  <span className="font-mono font-semibold">{formatNaira(calculatedPackagingFee)}</span>
                </div>
              )}

              {deliveryFee > 0 && (
                <div className="flex items-center justify-between text-xs text-stone-300">
                  <span>Delivery Fee:</span>
                  <span className="font-mono font-semibold">{formatNaira(deliveryFee)}</span>
                </div>
              )}

              {discountAmount > 0 && (
                <div className="flex items-center justify-between text-xs text-amber-300">
                  <span>Discount Applied:</span>
                  <span className="font-mono font-semibold">-{formatNaira(discountAmount)}</span>
                </div>
              )}

              <div className="border-t border-stone-800 pt-2 flex items-center justify-between">
                <div>
                  <div className="text-[11px] text-stone-400">Previous Total: {formatNaira(previousTotal)}</div>
                  <div className="text-sm font-black text-white">New Total: {formatNaira(newGrandTotal)}</div>
                </div>

                {/* Price Difference Indicator */}
                <div className="text-right">
                  {priceDiff > 0 ? (
                    <div className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-500/20 text-amber-300 border border-amber-500/30 text-xs font-bold">
                      <TrendingUp size={14} />
                      <span>Balance Due: +{formatNaira(priceDiff)}</span>
                    </div>
                  ) : priceDiff < 0 ? (
                    <div className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 text-xs font-bold">
                      <TrendingDown size={14} />
                      <span>Refund Due: -{formatNaira(Math.abs(priceDiff))}</span>
                    </div>
                  ) : (
                    <div className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-stone-800 text-stone-400 border border-stone-700 text-xs font-medium">
                      <span>No Price Change</span>
                    </div>
                  )}
                </div>
              </div>
            </div>
          </form>

          {/* Footer Buttons */}
          <div className="px-5 py-3.5 border-t border-stone-200 bg-stone-50 flex items-center justify-between shrink-0">
            <button
              type="button"
              onClick={onClose}
              disabled={submitting}
              className="px-4 py-2 border border-stone-300 rounded-xl text-stone-700 hover:bg-stone-200/60 font-semibold text-xs transition-colors"
            >
              Cancel
            </button>
            <button
              type="button"
              onClick={handleSubmit}
              disabled={submitting || items.length === 0}
              className="inline-flex items-center gap-2 px-5 py-2 bg-[#8B1A1A] hover:bg-[#6B1111] disabled:opacity-50 text-white font-bold rounded-xl text-xs shadow-md shadow-[#8B1A1A]/20 transition-all"
            >
              {submitting ? (
                <>
                  <div className="w-4 h-4 border-2 border-white border-t-transparent rounded-full animate-spin" />
                  <span>Saving Order...</span>
                </>
              ) : (
                <>
                  <Save size={15} />
                  <span>Save & Update Order</span>
                </>
              )}
            </button>
          </div>
        </motion.div>
      </div>
    </AnimatePresence>
  );
};
