/*
 | The ECharts build this app uses: only the bar, line, scatter and pie charts
 | and the grid, tooltip, legend, mark-line and graphic parts (the graphic
 | carries the total in a donut's hole), on the canvas renderer.
 | Loaded on demand by ./index.js.
 */
import * as echarts from 'echarts/core';
import { BarChart, LineChart, ScatterChart, PieChart } from 'echarts/charts';
import { GridComponent, TooltipComponent, LegendComponent, MarkLineComponent, GraphicComponent } from 'echarts/components';
import { CanvasRenderer } from 'echarts/renderers';

echarts.use([
    BarChart, LineChart, ScatterChart, PieChart,
    GridComponent, TooltipComponent, LegendComponent, MarkLineComponent, GraphicComponent,
    CanvasRenderer,
]);

export default echarts;
