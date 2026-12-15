"use client";

import { __, sprintf } from '@wordpress/i18n';

import {
  closestCenter,
  closestCorners,
  DndContext,
  DragOverlay,

  KeyboardSensor,
  MouseSensor,
  pointerWithin,
  TouchSensor,
  useDroppable,
  useSensor,
  useSensors,
} from "@dnd-kit/core";
import {
  arrayMove,
  horizontalListSortingStrategy,
  SortableContext,
  sortableKeyboardCoordinates,
  useSortable,
} from "@dnd-kit/sortable";
import { CSS } from "@dnd-kit/utilities";
import {
  createContext,
  useCallback,
  useContext,
  useState,
} from "react";

// Sortable columns and cards wrap inputs (the composer, column rename), and
// dnd-kit's activators fire on any keydown or pointerdown that bubbles up
// from inside them: Space lifted the column instead of typing a space, and
// dragging to select text could lift it too. Editable targets are theirs.
function isEditableTarget(target) {
  if (!target || typeof target.closest !== "function") return false;
  return !!target.closest(
    'input, textarea, select, [contenteditable=""], [contenteditable="true"]',
  );
}

function ignoreEditable(Sensor) {
  return class extends Sensor {
    static activators = Sensor.activators.map(({ eventName, handler }) => ({
      eventName,
      handler: (event, ...rest) =>
        isEditableTarget(event.target) ? false : handler(event, ...rest),
    }));
  };
}

const EditableSafeMouseSensor = ignoreEditable(MouseSensor);
const EditableSafeTouchSensor = ignoreEditable(TouchSensor);
const EditableSafeKeyboardSensor = ignoreEditable(KeyboardSensor);
import { createPortal } from "react-dom";
import tunnel from "tunnel-rat";

import { ScrollArea, ScrollBar } from "@/components/ui/scroll-area";
import { cn } from "@/lib/utils";

const t = tunnel();

const KanbanContext = createContext({
  columns: [],
  data: [],
  activeCardId: null,
  activeColumnId: null,
});

export const KanbanBoard = ({ id, children, className }) => {
  const {
    attributes,
    listeners,
    setNodeRef: setSortableRef,
    transform,
    transition,
    isDragging,
  } = useSortable({
    id,
    data: { type: "column" },
  });
  const { isOver, setNodeRef: setDroppableRef } = useDroppable({ id });
  const { activeColumnId } = useContext(KanbanContext);

  // A column is being dragged over this column (not a card)
  const isColumnOver = activeColumnId && isOver && activeColumnId !== id;

  // dnd-kit's own sorting motion: cards and columns glide into place while dragging.
  const style = {
    transform: CSS.Transform.toString(transform),
    transition,
  };

  return (
    <div
      style={style}
      ref={(node) => {
        setSortableRef(node);
        setDroppableRef(node);
      }}
      {...attributes}
      {...listeners}
      className={cn(
        "flex size-full min-h-40 flex-col overflow-hidden rounded-xl border border-pm-border/50 bg-pm-surface-muted/70 text-sm cursor-grab active:cursor-grabbing",
        // Card dragged over this column
        isOver && !activeColumnId && "ring-2 ring-pm-accent/50 border-pm-accent/30 bg-pm-accent/5",
        // Column dragged over this column — distinct highlight
        isColumnOver && "ring-2 ring-blue-400 border-blue-400 bg-blue-50/60 scale-[1.01]",
        // This column is being dragged
        isDragging && "opacity-40 scale-[0.97]",
        className
      )}
    >
      {children}
    </div>
  );
};

export const KanbanCard = ({
  id,
  name,
  children,
  className,
  onCardClick,
}) => {
  const {
    attributes,
    listeners,
    setNodeRef,
    transform,
    transition,
    isDragging,
  } = useSortable({
    id,
    data: { type: "card" },
  });
  const { activeCardId } = useContext(KanbanContext);

  // dnd-kit's own sorting motion: cards and columns glide into place while dragging.
  const style = {
    transform: CSS.Transform.toString(transform),
    transition,
  };

  return (
    <>
      <div
        style={style}
        ref={setNodeRef}
        {...attributes}
        {...listeners}
        className={cn(
          isDragging && "opacity-40 pointer-events-none",
          className
        )}
        onClick={!isDragging ? (e) => { if (e.currentTarget.contains(e.target)) onCardClick?.(e) } : undefined}
      >
        {children ?? <p className="m-0 font-medium text-sm">{name}</p>}
      </div>
      {activeCardId === id && (
        <t.In>
          <div className="rounded-lg shadow-xl ring-2 ring-pm-accent/40 opacity-95 rotate-1 scale-[1.02]">
            {children ?? <p className="m-0 font-medium text-sm">{name}</p>}
          </div>
        </t.In>
      )}
    </>
  );
};

export const KanbanCards = ({
  children,
  className,
  ...props
}) => {
  const { data } = useContext(KanbanContext);
  const filteredData = data.filter((item) => item.column === props.id);
  const items = filteredData.map((item) => item.id);

  return (
    <ScrollArea className="overflow-hidden">
      <SortableContext items={items}>
        <div
          className={cn("flex flex-grow flex-col gap-3 p-3", className)}
          {...props}
        >
          {filteredData.map(children)}
        </div>
      </SortableContext>
      <ScrollBar orientation="vertical" />
    </ScrollArea>
  );
};

export const KanbanHeader = ({ className, ...props }) => (
  <div className={cn("m-0 font-semibold text-sm text-pm-text-primary", className)} {...props} />
);

export const KanbanProvider = ({
  children,
  onDragStart,
  onDragEnd,
  onDragOver,
  onColumnReorder,
  className,
  columns,
  data,
  onDataChange,
  ...props
}) => {
  const [activeCardId, setActiveCardId] = useState(null);
  const [activeColumnId, setActiveColumnId] = useState(null);

  const sensors = useSensors(
    useSensor(EditableSafeMouseSensor, { activationConstraint: { distance: 8 } }),
    useSensor(EditableSafeTouchSensor, { activationConstraint: { delay: 200, tolerance: 5 } }),
    // Without a keyboard sensor the board is pointer-only, while every card
    // still exposes role=button, tabindex=0 and dnd-kit's "press space bar to
    // lift" hint, so a keyboard or screen-reader user is told to do something
    // that does nothing.
    useSensor(EditableSafeKeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates }),
  );

  const columnIds = columns.map((c) => c.id);

  const handleDragStart = (event) => {
    const { active } = event;
    const type = active.data?.current?.type;

    if (type === "column") {
      setActiveColumnId(active.id);
    } else {
      const card = data.find((item) => item.id === active.id);
      if (card) {
        setActiveCardId(active.id);
      }
    }
    onDragStart?.(event);
  };

  const handleDragOver = (event) => {
    const { active, over } = event;

    if (!over) return;

    // Skip card-over logic when dragging a column
    if (active.data?.current?.type === "column") return;

    const activeItem = data.find((item) => item.id === active.id);
    const overItem = data.find((item) => item.id === over.id);

    if (!activeItem) return;

    const activeColumn = activeItem.column;
    const overColumn =
      overItem?.column ||
      columns.find((col) => col.id === over.id)?.id ||
      columns[0]?.id;

    if (activeColumn !== overColumn) {
      let newData = [...data];
      const activeIndex = newData.findIndex((item) => item.id === active.id);
      const overIndex = newData.findIndex((item) => item.id === over.id);

      newData[activeIndex].column = overColumn;
      newData = arrayMove(newData, activeIndex, overIndex);

      onDataChange?.(newData);
    }

    onDragOver?.(event);
  };

  const handleDragEnd = (event) => {
    const { active, over } = event;

    // Handle column reorder
    if (active.data?.current?.type === "column") {
      setActiveColumnId(null);
      if (over && active.id !== over.id) {
        const oldIndex = columns.findIndex((c) => c.id === active.id);
        const newIndex = columns.findIndex((c) => c.id === over.id);
        if (oldIndex !== -1 && newIndex !== -1) {
          const reordered = arrayMove(columns, oldIndex, newIndex);
          onColumnReorder?.(reordered);
        }
      }
      return;
    }

    // Handle card reorder
    setActiveCardId(null);
    onDragEnd?.(event);

    if (!over || active.id === over.id) return;

    let newData = [...data];
    const oldIndex = newData.findIndex((item) => item.id === active.id);
    const newIndex = newData.findIndex((item) => item.id === over.id);
    newData = arrayMove(newData, oldIndex, newIndex);
    onDataChange?.(newData);
  };

  // `over.id` is a card id when the card is dropped on another card, so the
  // column has to be resolved through that card, the way handleDragOver does.
  const resolveColumnName = (overId) => {
    if (overId === undefined || overId === null) return undefined;
    const overItem = data.find((item) => item.id === overId);
    const columnId = overItem?.column ?? overId;
    return columns.find((column) => column.id === columnId)?.name;
  };

  const announcements = {
    onDragStart({ active }) {
      if (active.data?.current?.type === "column") {
        const col = columns.find((c) => c.id === active.id);
        return sprintf(/* translators: %s: column name. */ __('Picked up the column "%s"', 'wedevs-project-manager'), col?.name);
      }
      const { name, column } = data.find((item) => item.id === active.id) ?? {};
      // `column` is the board id, so announcing it raw read as "from the 3 column".
      return sprintf(/* translators: 1: card title, 2: column name. */ __('Picked up the card "%1$s" from the "%2$s" column', 'wedevs-project-manager'), name, resolveColumnName(column));
    },
    onDragOver({ active, over }) {
      if (active.data?.current?.type === "column") return "";
      const { name, column } = data.find((item) => item.id === active.id) ?? {};
      const newColumn = resolveColumnName(over?.id) ?? resolveColumnName(column);
      return sprintf(/* translators: 1: card title, 2: column name. */ __('Dragged the card "%1$s" over the "%2$s" column', 'wedevs-project-manager'), name, newColumn);
    },
    onDragEnd({ active, over }) {
      if (active.data?.current?.type === "column") {
        const col = columns.find((c) => c.id === active.id);
        return sprintf(/* translators: %s: column name. */ __('Dropped the column "%s"', 'wedevs-project-manager'), col?.name);
      }
      const item = data.find((entry) => entry.id === active.id) ?? {};
      // A drop with no droppable under it lands back where it started, so fall
      // back to the card's own column instead of announcing "undefined".
      const newColumn = resolveColumnName(over?.id) ?? resolveColumnName(item.column);
      return sprintf(/* translators: 1: card title, 2: column name. */ __('Dropped the card "%1$s" into the "%2$s" column', 'wedevs-project-manager'), item.name, newColumn);
    },
    onDragCancel({ active }) {
      if (active.data?.current?.type === "column") {
        const col = columns.find((c) => c.id === active.id);
        return sprintf(/* translators: %s: column name. */ __('Cancelled dragging the column "%s"', 'wedevs-project-manager'), col?.name);
      }
      const { name } = data.find((item) => item.id === active.id) ?? {};
      return sprintf(/* translators: %s: card title. */ __('Cancelled dragging the card "%s"', 'wedevs-project-manager'), name);
    },
  };

  // Cards use pointerWithin (better for nested droppables), columns use
  // closestCenter. pointerWithin needs pointer coordinates, so during a
  // keyboard drag it returns nothing at all and a card could be lifted but
  // never dropped into another column: fall back to geometry in that case.
  const collisionDetection = useCallback(
    (args) => {
      if (activeColumnId) return closestCenter(args);
      const pointerCollisions = pointerWithin(args);
      return pointerCollisions.length > 0 ? pointerCollisions : closestCorners(args);
    },
    [activeColumnId],
  );

  return (
    <KanbanContext.Provider value={{ columns, data, activeCardId, activeColumnId }}>
      <DndContext
        accessibility={{ announcements }}
        collisionDetection={collisionDetection}
        onDragEnd={handleDragEnd}
        onDragOver={handleDragOver}
        onDragStart={handleDragStart}
        sensors={sensors}
        {...props}
      >
        <SortableContext items={columnIds} strategy={horizontalListSortingStrategy}>
          <div
            className={cn(
              "grid size-full auto-cols-fr grid-flow-col gap-4",
              className
            )}
          >
            {columns.map((column) => children(column))}
          </div>
        </SortableContext>
        {typeof window !== "undefined" &&
          createPortal(
            <DragOverlay>
              <t.Out />
            </DragOverlay>,
            document.body
          )}
      </DndContext>
    </KanbanContext.Provider>
  );
};
